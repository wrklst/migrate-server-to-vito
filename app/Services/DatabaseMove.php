<?php

namespace App\Services;

use App\Enums\Panel;
use App\Exceptions\StepBlocked;
use App\Exceptions\StepNotReady;
use App\Models\Server;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Moves the MySQL of a server to another server while it is in use, for servers whose sites must not go offline.
 *
 * The other server is filled with a copy of the whole instance over the private network (MySQL's clone plugin),
 * follows the first one through replication, and takes over in the second the first one is frozen: the replica
 * applies what is left, becomes writable, and every application that used the old address is given the new one.
 *
 * Three things are not optional, and the rehearsal showed why:
 * - Replication needs the binary log of the source. Where a panel switched it off, switching it on restarts MySQL,
 *   and that needs root: it is the one thing a person has to do.
 * - The source is frozen with super_read_only. The account applications of a panel use may hold SUPER, and plain
 *   read_only does not stop such an account, so writes would go on into a database nobody reads any more.
 * - A clone brings the accounts of the source along, root included. Vito reaches its MySQL as root through the
 *   socket, so root gets that way of logging in back before anything else happens on the new server.
 *
 * Passwords of the source travel in memory and on standard input only. Nothing of them is logged or kept.
 */
class DatabaseMove
{
    private const string REPLICA_USER = 'vito_migrator_repl';

    /**
     * What the source says about itself, and whether it can be the source of a move.
     *
     * @param  list<string>  $envFiles  Configuration files of sites on a Forge server; the account of one of them is used.
     * @return array{version: string, log_bin: bool, server_id: int, gigabytes: float, databases: int, clone: bool, other_engines: int, account: bool}
     */
    public function source(Server $source, Panel $panel, array $envFiles = []): array
    {
        $output = $this->onSource($source, $panel, $envFiles, <<<'BASH'
        q "select concat('FACT version ', @@version); select concat('FACT log_bin ', @@log_bin); select concat('FACT server_id ', @@server_id);
           select concat('FACT bytes ', ifnull(sum(data_length + index_length), 0)), concat('FACT databases ', count(distinct table_schema)) from information_schema.tables where table_schema not in ('mysql','sys','performance_schema','information_schema');
           select concat('FACT other_engines ', count(*)) from information_schema.tables where table_schema not in ('mysql','sys','performance_schema','information_schema') and table_type = 'BASE TABLE' and engine <> 'InnoDB';
           select concat('FACT clone ', count(*)) from information_schema.plugins where plugin_name = 'clone' and plugin_status = 'ACTIVE';" | tr '\t' '\n'
        BASH);

        $fact = fn (string $name): string => preg_match('/^FACT '.preg_quote($name, '/').' (.*)$/m', $output, $found) === 1 ? trim($found[1]) : '';

        return [
            'version' => $fact('version'),
            'log_bin' => $fact('log_bin') === '1',
            'server_id' => (int) $fact('server_id'),
            'gigabytes' => round((float) $fact('bytes') / 1024 ** 3, 1),
            'databases' => (int) $fact('databases'),
            'clone' => $fact('clone') === '1',
            'other_engines' => (int) $fact('other_engines'),
            'account' => str_contains($output, 'ACCOUNT ok'),
        ];
    }

    /**
     * Every address that has connected to the MySQL of the source since it was started, with how often. Whoever
     * is on this list and is not given the new address keeps talking to a server that no longer takes writes, so a
     * move is only made when every one of them is known.
     *
     * @param  list<string>  $envFiles
     * @return array<string, int> Address => connections. The server itself is left out.
     */
    public function clients(Server $source, Panel $panel, array $envFiles = []): array
    {
        $output = $this->onSource($source, $panel, $envFiles, 'q "select concat(\'CLIENT \', host, \' \', total_connections) from performance_schema.hosts where host is not null"');
        preg_match_all('/^CLIENT (\S+) (\d+)$/m', $output, $found, PREG_SET_ORDER);

        return collect($found)->reject(fn (array $client) => in_array($client[1], ['127.0.0.1', 'localhost', '::1'], true))
            ->mapWithKeys(fn (array $client) => [$client[1] => (int) $client[2]])->all();
    }

    /**
     * What the owner of a server runs once, with sudo, where its panel switched the binary log off.
     */
    public static function enableBinaryLog(): string
    {
        return "sudo sh -c \"grep -rlE '^(skip-log-bin|disable[-_]log[-_]bin)' /etc/mysql/ | sort -u | xargs -r sed -i --follow-symlinks -E 's/^(skip-log-bin|disable[-_]log[-_]bin).*/log_bin = mysql-bin\\nbinlog_expire_logs_seconds = 259200/' && systemctl restart mysql\"";
    }

    /**
     * Fill the target with a copy of the source and let it follow. The target's own MySQL is replaced as a whole,
     * so it must not hold anything yet.
     *
     * @param  list<string>  $envFiles
     * @return list<string> What was done.
     */
    public function start(Server $source, Panel $panel, string $sourceAddress, Server $target, string $targetAddress, array $envFiles = []): array
    {
        set_time_limit(0);

        $facts = $this->source($source, $panel, $envFiles);

        if (! $facts['account']) {
            throw new StepBlocked("No account on {$source->name} may copy and replicate its MySQL. It needs BACKUP_ADMIN, REPLICATION SLAVE and the right to freeze the server.");
        }

        if (! $facts['log_bin']) {
            throw new StepBlocked("The binary log of MySQL is switched off on {$source->name}, and replication needs it. Switching it on restarts MySQL, which interrupts every application for the time of the restart, and needs root. Run this on {$source->name} at a quiet moment, then run this step again:\n".self::enableBinaryLog());
        }

        if ($facts['other_engines'] > 0) {
            throw new StepBlocked("{$facts['other_engines']} tables on {$source->name} are not InnoDB. A clone copies only InnoDB data; these tables would arrive empty.");
        }

        $existing = (int) trim($this->root($target, "mysql -N -e \"select count(distinct table_schema) from information_schema.tables where table_schema not in ('mysql','sys','performance_schema','information_schema')\""));
        $replicating = str_contains($this->root($target, "mysql -e 'SHOW REPLICA STATUS\\G' 2> /dev/null | grep -c 'Source_Host: {$sourceAddress}' || true"), '1');

        if ($replicating) {
            return ["{$target->name} follows {$source->name} already."];
        }

        if ($existing > 0) {
            throw new StepBlocked("{$target->name} holds {$existing} databases already. The copy replaces the whole MySQL of the target, so it is only made onto an empty one.");
        }

        [$user, $password] = $this->replicationAccount($source, $panel, $envFiles, $targetAddress);
        $serverId = 1000 + (int) $target->id;

        $lines = [];

        if (! $facts['clone']) {
            $this->onSource($source, $panel, $envFiles, "q \"INSTALL PLUGIN clone SONAME 'mysql_clone.so'\"");
            $lines[] = "The clone plugin was loaded on {$source->name}; MySQL was not restarted for it.";
        }

        // The target: an ID of its own among the servers that replicate, the plugin, and the one donor it accepts.
        $prepared = $this->root($target, <<<BASH
        set -e
        printf '[mysqld]\\nserver_id = {$serverId}\\n' > /etc/mysql/mysql.conf.d/zz-vito-migrator.cnf
        [ "\$(mysql -N -e 'select @@server_id')" = "{$serverId}" ] || systemctl restart mysql
        mysql -N -e "select count(*) from information_schema.plugins where plugin_name = 'clone'" | grep -q 1 || mysql -e "INSTALL PLUGIN clone SONAME 'mysql_clone.so'"
        mysql -e "SET GLOBAL clone_valid_donor_list = '{$sourceAddress}:3306'"
        mysql -N -e "select concat('VERSION ', @@version)"
        BASH);

        $series = fn (string $version): string => implode('.', array_slice(explode('.', $version), 0, 2));
        $targetVersion = preg_match('/^VERSION (\S+)/m', $prepared, $found) === 1 ? $found[1] : '';

        if ($series($targetVersion) !== $series($facts['version'])) {
            throw new StepBlocked("MySQL on {$target->name} is {$targetVersion}, on {$source->name} {$facts['version']}. A clone needs the same series on both.");
        }

        $started = microtime(true);
        $clone = "CLONE INSTANCE FROM '{$user}'@'{$sourceAddress}':3306 IDENTIFIED BY ".self::quote($password).';';
        $cloned = $this->root($target, "mysql 2>&1 <<'SQL' || true\n{$clone}\nSQL");

        // The statement ends with the restart of the server it ran on: "lost connection" is how success looks.
        if (preg_match('/ERROR (?!3707|2013)\d+/', $cloned) === 1) {
            throw new RuntimeException("The copy from {$source->name} did not start: ".Str::limit(trim($cloned), 300));
        }

        // Root of the target logs in through the socket again, which is how Vito reaches its MySQL. One start with a
        // file of statements does it, whatever password the source gave root; the file does not stay.
        $this->root($target, <<<'BASH'
        set -e
        for i in $(seq 1 60); do systemctl is-active --quiet mysql && [ -S /var/run/mysqld/mysqld.sock ] && break; sleep 2; done
        install -m 600 -o mysql -g mysql /dev/null /var/lib/mysql-files/vito-migrator-root.sql
        echo "ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket;" > /var/lib/mysql-files/vito-migrator-root.sql
        printf '[mysqld]\ninit_file = /var/lib/mysql-files/vito-migrator-root.sql\n' > /etc/mysql/mysql.conf.d/zz-vito-migrator-init.cnf
        systemctl restart mysql
        rm -f /etc/mysql/mysql.conf.d/zz-vito-migrator-init.cnf /var/lib/mysql-files/vito-migrator-root.sql
        mysql -N -e "select 1" > /dev/null
        BASH);

        $state = trim($this->root($target, "mysql -N -e \"select concat(state, ' ', binlog_file, ' ', binlog_position) from performance_schema.clone_status\""));

        if (preg_match('/^Completed (\S+) (\d+)$/', $state, $position) !== 1) {
            throw new RuntimeException("The copy from {$source->name} did not complete: ".Str::limit($state, 200));
        }

        $follow = "SET GLOBAL super_read_only = ON; CHANGE REPLICATION SOURCE TO SOURCE_HOST='{$sourceAddress}', SOURCE_PORT=3306, SOURCE_USER='{$user}', SOURCE_PASSWORD=".self::quote($password)
            .", SOURCE_LOG_FILE='{$position[1]}', SOURCE_LOG_POS={$position[2]}, GET_SOURCE_PUBLIC_KEY=1; START REPLICA;";
        $this->root($target, "mysql <<'SQL'\n{$follow}\nSQL");

        return [
            ...$lines,
            "{$facts['databases']} databases ({$facts['gigabytes']} GB) of {$source->name} were copied to {$target->name} in ".round(microtime(true) - $started).' seconds while they were in use. Nothing was stopped on '.$source->name.'.',
            "Root of MySQL on {$target->name} logs in through the socket again, as Vito needs it; every other account is as on {$source->name}.",
            "{$target->name} follows {$source->name} from {$position[1]}:{$position[2]} and takes no writes of its own.",
        ];
    }

    /** What somebody set on a MySQL for the load it carries, and what its queries rely on. */
    private const array SETTINGS = [
        'max_connections', 'innodb_buffer_pool_size', 'innodb_buffer_pool_instances', 'innodb_redo_log_capacity', 'innodb_io_capacity', 'innodb_io_capacity_max',
        'innodb_read_io_threads', 'innodb_write_io_threads', 'innodb_page_cleaners', 'innodb_purge_threads', 'innodb_log_buffer_size', 'innodb_flush_neighbors',
        'innodb_flush_log_at_trx_commit', 'sync_binlog', 'binlog_expire_logs_seconds', 'table_open_cache', 'table_definition_cache', 'thread_cache_size',
        'tmp_table_size', 'max_heap_table_size', 'sort_buffer_size', 'join_buffer_size', 'read_rnd_buffer_size', 'max_allowed_packet',
        'group_concat_max_len', 'wait_timeout', 'interactive_timeout', 'skip_name_resolve', 'sql_mode', 'transaction_isolation',
    ];

    /**
     * Give the target the settings the source runs with. A copy brings the data and the accounts, not the
     * configuration: a fresh MySQL holds 128 MB in memory and lets 151 connections in. MySQL is restarted for it,
     * so this is only done while the target follows and no application uses it.
     *
     * @param  list<string>  $envFiles
     * @return bool Whether something was changed.
     */
    public function carrySettings(Server $source, Panel $panel, Server $target, array $envFiles = []): bool
    {
        $names = implode(',', array_map(fn (string $name) => "'{$name}'", self::SETTINGS));
        $output = $this->onSource($source, $panel, $envFiles, "q \"select concat('SET ', variable_name, '=', variable_value) from performance_schema.global_variables where variable_name in ({$names})\"");
        preg_match_all('/^SET ([a-z_]+)=([\w,.-]*)$/m', $output, $found, PREG_SET_ORDER);
        $settings = collect($found)->mapWithKeys(fn (array $setting) => [$setting[1] => $setting[2]])->only(self::SETTINGS)->sortKeys();

        if (! $settings->has(['max_connections', 'innodb_buffer_pool_size'])) {
            throw new RuntimeException("The settings of MySQL on {$source->name} could not be read. Nothing was changed.");
        }

        $memory = (int) $settings->pull('innodb_buffer_pool_size');
        $lines = $settings->map(fn (string $value, string $name) => "{$name} = ".(str_contains($value, ',') || $value === '' ? "\"{$value}\"" : $value))->implode("\n");

        $state = trim($this->root($target, <<<BASH
        set -e
        FILE=/etc/mysql/mysql.conf.d/zz-vito-migrator-settings.cnf
        NEW=\$(mktemp)
        # Never more memory than this machine can spare.
        MOST=\$(( \$(awk '/^MemTotal/{print \$2}' /proc/meminfo) * 1024 / 100 * 70 )); POOL={$memory}; [ "\$POOL" -le "\$MOST" ] || POOL=\$MOST
        cat > "\$NEW" <<'SETTINGS'
        # Written by the Vito migrator: how MySQL was set on the server the databases came from.
        [mysqld]
        {$lines}
        SETTINGS
        echo "innodb_buffer_pool_size = \$POOL" >> "\$NEW"
        if cmp -s "\$NEW" "\$FILE"; then rm -f "\$NEW"; echo SETTINGS present; exit 0; fi
        mysql -e "SHOW REPLICA STATUS\\G" | grep -q 'Source_Host:' || { rm -f "\$NEW"; echo SETTINGS busy; exit 0; }
        install -m 644 "\$NEW" "\$FILE"; rm -f "\$NEW"
        mkdir -p /etc/systemd/system/mysql.service.d
        printf '[Service]\\nLimitNOFILE=200000\\n' > /etc/systemd/system/mysql.service.d/vito-migrator.conf
        systemctl daemon-reload
        if ! systemctl restart mysql || ! mysql -N -e 'select 1' > /dev/null; then
            rm -f "\$FILE"; systemctl restart mysql; mysql -e 'SET GLOBAL super_read_only = ON'; echo SETTINGS refused; exit 0
        fi
        # That it takes no writes of its own does not outlive a restart.
        mysql -e 'SET GLOBAL super_read_only = ON'
        echo SETTINGS written
        BASH));

        return match (true) {
            str_ends_with($state, 'SETTINGS present') => false,
            str_ends_with($state, 'SETTINGS written') => true,
            str_ends_with($state, 'SETTINGS busy') => throw new RuntimeException("{$target->name} does not follow {$source->name}, so its MySQL is not restarted for other settings."),
            default => throw new RuntimeException("MySQL on {$target->name} does not start with the settings of {$source->name}. It runs with its own again; nothing was switched."),
        };
    }

    /**
     * How far the target is behind. Throws while it has not caught up or does not follow.
     */
    public function lag(Server $target): int
    {
        $status = $this->root($target, "mysql -e 'SHOW REPLICA STATUS\\G'");
        $value = fn (string $name): string => preg_match('/^\s*'.preg_quote($name, '/').': (.*)$/m', $status, $found) === 1 ? trim($found[1]) : '';

        if ($value('Replica_IO_Running') !== 'Yes' || $value('Replica_SQL_Running') !== 'Yes') {
            throw new RuntimeException("{$target->name} does not follow its source: ".(Str::limit($value('Last_IO_Error').' '.$value('Last_SQL_Error'), 300) ?: 'replication is not running').'.');
        }

        if (! is_numeric($value('Seconds_Behind_Source'))) {
            throw new StepNotReady("{$target->name} has not told yet how far it is behind. Check again in a moment.");
        }

        return (int) $value('Seconds_Behind_Source');
    }

    /**
     * The second it is about: freeze the source, let the target apply what is left, and make it the one that
     * takes writes. Returns how long the source was frozen before the target took over, in seconds.
     *
     * @param  list<string>  $envFiles
     */
    public function takeOver(Server $source, Panel $panel, Server $target, array $envFiles = []): float
    {
        $started = microtime(true);
        $position = $this->onSource($source, $panel, $envFiles, 'q "SET GLOBAL super_read_only = ON; SHOW BINARY LOG STATUS" | cut -f1,2');

        if (preg_match('/^(\S+)\s+(\d+)$/m', $position, $found) !== 1) {
            throw new RuntimeException("{$source->name} could not be frozen, or did not tell where its binary log stands. Nothing else was changed; look at it before anything goes on.");
        }

        try {
            $waited = trim($this->root($target, "mysql -N -e \"SELECT SOURCE_POS_WAIT('{$found[1]}', {$found[2]}, 60)\""));

            if ($waited === 'NULL' || $waited === '-1' || $waited === '') {
                throw new RuntimeException("{$target->name} did not reach {$found[1]}:{$found[2]} within a minute.");
            }

            $this->root($target, 'mysql -e "STOP REPLICA; RESET REPLICA ALL; SET GLOBAL super_read_only = OFF; SET GLOBAL read_only = OFF;"');
        } catch (RuntimeException $exception) {
            // The target did not take over: the source takes writes again, and nothing is lost but these seconds.
            rescue(fn () => $this->onSource($source, $panel, $envFiles, 'q "SET GLOBAL super_read_only = OFF; SET GLOBAL read_only = OFF"'), report: false);

            throw new RuntimeException($exception->getMessage()." {$source->name} takes writes again; the move did not happen.");
        }

        return round(microtime(true) - $started, 1);
    }

    /**
     * After the move the old source keeps what it had, frozen. The account root made for the move on a Vito source
     * goes, on the source and on the target, which got it with the copy.
     */
    public function cleanUp(Server $source, Panel $panel, ?Server $target = null): void
    {
        if ($panel !== Panel::Vito) {
            return;
        }

        $drop = "DROP USER IF EXISTS '".self::REPLICA_USER."'@'%';";
        rescue(fn () => $this->root($source, "mysql -e \"SET GLOBAL super_read_only = OFF; {$drop} SET GLOBAL super_read_only = ON;\""), report: false);

        if ($target !== null) {
            rescue(fn () => $this->root($target, "mysql -e \"{$drop}\""), report: false);
        }
    }

    /**
     * The account the target logs in to the source with. A Forge server has none that may create accounts, so the
     * account of its applications is used; on a server of Vito root makes one for the move.
     *
     * @param  list<string>  $envFiles
     * @return array{0: string, 1: string}
     */
    private function replicationAccount(Server $source, Panel $panel, array $envFiles, string $targetAddress): array
    {
        if ($panel === Panel::Vito) {
            $password = Str::password(32, symbols: false);
            $user = self::REPLICA_USER;
            $sql = "CREATE USER IF NOT EXISTS '{$user}'@'%' IDENTIFIED BY '{$password}'; ALTER USER '{$user}'@'%' IDENTIFIED BY '{$password}'; GRANT BACKUP_ADMIN, REPLICATION SLAVE, REPLICATION CLIENT ON *.* TO '{$user}'@'%';";
            $this->root($source, "mysql <<'SQL'\n{$sql}\nSQL");

            return [$user, $password];
        }

        $output = $this->onSource($source, $panel, $envFiles, 'echo "CRED $(printf %s "$DBU" | base64 -w0) $(printf %s "$DBP" | base64 -w0)"');

        if (preg_match('/^CRED (\S+) (\S+)$/m', $output, $found) !== 1) {
            throw new RuntimeException("The account for the copy could not be read on {$source->name}.");
        }

        return [(string) base64_decode($found[1], true), (string) base64_decode($found[2], true)];
    }

    /**
     * Run MySQL statements on the source. On a Forge server as the account of one of its applications, picked on
     * the server itself by what it may do; on a server of Vito as root. `q "<sql>"` runs a statement.
     *
     * @param  list<string>  $envFiles
     */
    private function onSource(Server $source, Panel $panel, array $envFiles, string $script): string
    {
        if ($panel === Panel::Vito) {
            return $this->root($source, "q() { mysql -N -e \"\$1\"; }\necho 'ACCOUNT ok'\n{$script}");
        }

        $files = implode(' ', array_map('escapeshellarg', array_filter($envFiles, fn (string $file) => preg_match('#^/[\w./@+-]+$#', $file) === 1)));

        $preamble = <<<BASH
        value() { grep -m1 "^\$1=" "\$2" 2> /dev/null | cut -d= -f2- | sed -E "s/^[\\"']//; s/[\\"']\$//"; }
        DBU=; DBP=
        for file in {$files}; do
            U=\$(value DB_USERNAME "\$file"); P=\$(value DB_PASSWORD "\$file"); [ -n "\$U" ] || continue
            G=\$(MYSQL_PWD="\$P" mysql --no-defaults -h 127.0.0.1 -u "\$U" -N -e "show grants" 2> /dev/null) || continue
            if echo "\$G" | grep -q BACKUP_ADMIN && echo "\$G" | grep -q "REPLICATION SLAVE" && echo "\$G" | grep -qE "SUPER|SYSTEM_VARIABLES_ADMIN"; then DBU=\$U; DBP=\$P; break; fi
        done
        [ -n "\$DBU" ] && echo "ACCOUNT ok" || { echo "ACCOUNT none"; exit 0; }
        q() { MYSQL_PWD="\$DBP" mysql --no-defaults -h 127.0.0.1 -u "\$DBU" -N -e "\$1"; }
        BASH;

        return Process::timeout(600)->input($preamble."\n".$script)->run($this->ssh($source, TransferScript::loginUser($panel)).' bash -s')->throw()->output();
    }

    private function root(Server $server, string $script): string
    {
        return Process::timeout(6 * 3600)->input($script)->run($this->ssh($server, TransferScript::loginUser(Panel::Vito))." 'sudo bash -s'")->throw()->output();
    }

    private function ssh(Server $server, string $user): string
    {
        return "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 -p {$server->ssh_port} {$user}@{$server->ip_address}";
    }

    /**
     * A value as a string of SQL. Passwords are made of what a panel generates; anything else is refused rather
     * than escaped by guesswork.
     */
    private static function quote(string $value): string
    {
        if (preg_match('/^[\x21-\x7e]+$/', $value) !== 1 || str_contains($value, "'") || str_contains($value, '\\')) {
            throw new RuntimeException('The password of the account for the copy holds characters this tool does not put into a statement.');
        }

        return "'{$value}'";
    }
}
