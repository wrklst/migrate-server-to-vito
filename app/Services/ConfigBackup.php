<?php

namespace App\Services;

use App\Exceptions\StepBlocked;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A copy of everything a server is configured with, taken before the server is wiped: the configuration
 * files of Nginx, PHP, MySQL and Redis, their effective settings, cron tables, and the configuration files
 * of every site. It is kept on this machine, so custom settings can be looked up and restored later.
 */
class ConfigBackup
{
    public static function relativePath(Server $server): string
    {
        return 'config-backups/'.Str::slug($server->name).'-'.str_replace('.', '-', $server->ip_address).'.tar.gz';
    }

    public static function path(Server $server): string
    {
        return Storage::disk('local')->path(self::relativePath($server));
    }

    /**
     * The commands that collect the configuration on the server and download it to this machine.
     */
    public static function script(Server $server): string
    {
        $user = TransferScript::loginUser($server->panel);
        $ssh = TransferScript::ssh($server, $user);
        $scp = 'scp'.($server->ssh_port === 22 ? '' : " -P {$server->ssh_port}");
        $local = self::path($server);

        $sites = Site::query()->where('origin_server_id', $server->id)->orWhere('current_server_id', $server->id)->orderBy('domain')->get()
            ->map(fn (Site $site) => $site->domain.':'.TransferScript::sitePath($server->panel, $site))
            ->implode(' ');

        return <<<BASH
        # 1. Upload the script that collects the configuration on {$server->name}.
        {$ssh} 'cat > config-backup.sh' <<'REMOTE'
        B=\$(mktemp -d); mkdir -p \$B/etc \$B/runtime \$B/sites
        HOME_DIR=\$(eval echo ~\${SUDO_USER:-\$USER})

        # Configuration files as they are on disk.
        for path in /etc/nginx /etc/php /etc/mysql /etc/redis /etc/supervisor /etc/cron.d /etc/crontab /etc/logrotate.d \\
            /etc/letsencrypt/renewal /etc/ssh/sshd_config /etc/sysctl.conf /etc/sysctl.d /etc/security/limits.conf /etc/fail2ban /etc/ufw; do
            [ -e \$path ] && cp -a --parents \$path \$B/etc/ 2>/dev/null
        done
        mv \$B/etc/etc/* \$B/etc/ 2>/dev/null; rmdir \$B/etc/etc 2>/dev/null

        # Settings as they are in effect, including defaults that are in no file.
        nginx -T > \$B/runtime/nginx.txt 2>&1
        for php in /usr/bin/php[0-9]*.[0-9]*; do
            [ -x \$php ] || continue
            v=\$(basename \$php)
            \$php -i > \$B/runtime/\$v-cli.txt 2>&1
            \$php -m > \$B/runtime/\$v-modules.txt 2>&1
            [ -x /usr/sbin/\${v/php/php-fpm} ] && /usr/sbin/\${v/php/php-fpm} -tt > \$B/runtime/\$v-fpm.txt 2>&1
        done
        mysql -e 'SHOW GLOBAL VARIABLES' > \$B/runtime/mysql-variables.txt 2>&1
        mysql -e 'SELECT user, host, plugin FROM mysql.user' > \$B/runtime/mysql-users.txt 2>&1
        mysql -e 'SHOW DATABASES' > \$B/runtime/mysql-databases.txt 2>&1
        redis-cli CONFIG GET '*' > \$B/runtime/redis.txt 2>&1
        for user in \$(cut -d: -f1 /etc/passwd); do
            crontab -l -u \$user > \$B/runtime/crontab-\$user.txt 2>/dev/null || rm -f \$B/runtime/crontab-\$user.txt
        done
        dpkg -l > \$B/runtime/packages.txt 2>&1
        systemctl list-units --type=service --state=running > \$B/runtime/services.txt 2>&1
        ufw status verbose > \$B/runtime/firewall.txt 2>&1
        timedatectl > \$B/runtime/time.txt 2>&1
        df -h > \$B/runtime/disk.txt 2>&1

        # The configuration files of every site, next to the Nginx files that mention it.
        for entry in {$sites}; do
            domain=\${entry%%:*}; path=\${entry#*:}
            mkdir -p \$B/sites/\$domain
            for file in wp-config.php .env .user.ini .htaccess php.ini; do
                for dir in \$path \$path/.. \$path/current; do
                    [ -f \$dir/\$file ] && cp -a \$dir/\$file \$B/sites/\$domain/ && break
                done
            done
            grep -rl -- "\$domain" /etc/nginx /etc/php 2>/dev/null > \$B/sites/\$domain/config-files.txt

            # The password file of a site that is protected with basic auth.
            for file in \$( (cat \$B/sites/\$domain/config-files.txt; find /etc/nginx -type f -path "*\$domain*" 2>/dev/null) | sort -u | xargs -r grep -hoE "auth_basic_user_file[[:space:]]+[^;]+" 2>/dev/null | awk '{print \$2}' | sort -u); do
                [ -f "\$file" ] && cp "\$file" \$B/sites/\$domain/htpasswd && break
            done

            # The certificate of the site with its key, the one that is valid longest. A site that is restored on the
            # rebuilt server answers with it right away, before a new one is issued there.
            best=""; best_end=0
            for live in /etc/letsencrypt/live/*/; do
                [ -f "\$live/fullchain.pem" ] && [ -f "\$live/privkey.pem" ] || continue
                openssl x509 -in "\$live/fullchain.pem" -noout -ext subjectAltName 2>/dev/null | grep -qE "DNS:\$domain(,|[[:space:]]*\$)" || continue
                end=\$(date -d "\$(openssl x509 -in "\$live/fullchain.pem" -noout -enddate | cut -d= -f2)" +%s 2>/dev/null || echo 0)
                [ "\$end" -gt "\$best_end" ] && best=\$live && best_end=\$end
            done
            [ -n "\$best" ] && mkdir -p \$B/sites/\$domain/certificate && cp -L "\$best/fullchain.pem" "\$best/privkey.pem" \$B/sites/\$domain/certificate/
        done

        tar -czf \$HOME_DIR/config-backup.tar.gz -C \$B . && rm -rf \$B
        chown \${SUDO_USER:-\$USER} \$HOME_DIR/config-backup.tar.gz && chmod 600 \$HOME_DIR/config-backup.tar.gz && ls -lh \$HOME_DIR/config-backup.tar.gz
        REMOTE

        # 2. Run it as {$user} with sudo; it asks for the sudo password if the server needs one.
        {$ssh} -t 'sudo bash config-backup.sh'

        # 3. Download the archive to this machine and remove it from the server. It holds passwords, keys and the certificates of the sites with their private keys, so it stays here only.
        mkdir -p "\$(dirname "{$local}")"
        {$scp} {$user}@{$server->ip_address}:config-backup.tar.gz "{$local}"
        {$ssh} 'rm -f config-backup.tar.gz config-backup.sh'
        BASH;
    }

    /**
     * The password file of a site that was protected with basic auth, from the backup.
     */
    public static function htpasswd(Server $server, Site $site): ?string
    {
        $path = self::path($server);

        if (! is_file($path)) {
            return null;
        }

        $content = trim(Process::run(['tar', '-xzOf', $path, "./sites/{$site->domain}/htpasswd"])->output());

        return preg_match('/^[^:\s]+:\S+/m', $content) === 1 ? $content : null;
    }

    /**
     * How the old vhost of a site answered requests, where somebody changed it by hand: the index files, and what
     * `location /` tried before giving up. A static site that serves /about from about.html depends on it.
     *
     * Also every location the old vhost closed with `deny all`, such as SpinupWP's rule for .ini, .log and .conf
     * files or one somebody added for the data files of an application: what was not reachable stays unreachable.
     *
     * @return array{index: string|null, try_files: string|null, error_page: string|null, deny: list<string>}|null Null when the backup
     *                                                                                                             has no vhost of the site.
     */
    public static function routing(Server $server, Site $site): ?array
    {
        $path = self::path($server);

        if (! is_file($path)) {
            return null;
        }

        $read = fn (string $file): string => Process::run(['tar', '-xzOf', $path, "./etc/nginx/{$file}"])->output();

        // SpinupWP keeps the vhost of a site in a directory of its name, Forge in a file of its name that includes
        // the body of the server block from another file.
        $vhost = $read("sites-available/{$site->domain}/{$site->domain}");

        if (trim($vhost) === '') {
            $vhost = $read("sites-available/{$site->domain}");

            if (preg_match('#include\s+(forge-conf/\d+/site\.conf);#', $vhost, $included) === 1) {
                $vhost .= "\n".$read($included[1]);
            }
        }

        $vhost = (string) preg_replace('/#[^\n]*/', '', $vhost);

        if (trim($vhost) === '') {
            return null;
        }

        $block = $tries = $index = $error = [];

        if (preg_match('/location\s+\/\s*\{([^}]*)\}/', $vhost, $block) === 1) {
            preg_match('/try_files\s+([$\w\s.\/=?-]+);/', $block[1], $tries);
            preg_match('/error_page\s+(\d{3}(?:\s+\d{3})*\s+\/[\w.\/-]+);/', $block[1], $error);
        }

        preg_match('/^\s*index\s+([\w\s.-]+);/m', $vhost, $index);
        preg_match_all('/location\s+(~\*?|=|\^~)\s+(\S+)\s*\{\s*deny\s+all;\s*\}/', $vhost, $denied, PREG_SET_ORDER);

        $squeeze = fn (string $text): string => trim((string) preg_replace('/\s+/', ' ', $text));

        return [
            'index' => isset($index[1]) ? $squeeze($index[1]) : null,
            'try_files' => isset($tries[1]) ? $squeeze($tries[1]) : null,
            'error_page' => isset($error[1]) ? $squeeze($error[1]) : null,
            // Hidden files are closed by the new vhost anyway. A pattern that could end the rule early is not taken over.
            'deny' => collect($denied)
                ->reject(fn (array $rule) => str_contains($rule[2], '/\.') || preg_match('/[;{}"\']/', $rule[2]) === 1)
                ->map(fn (array $rule) => "{$rule[1]} {$rule[2]}")->unique()->values()->all(),
        ];
    }

    /**
     * What Forge wrote into the server block of a site that passes requests on to an application, and which of the
     * additional domains of the site answered with it instead of redirecting to the main domain.
     *
     * Forge keeps the body of the server block in a file of its own that the vhost of every domain of the site
     * includes. It is taken over as it is, without what the new vhost says itself: where the logs go, the rule
     * that closes hidden files, and the directory Forge filled with its own rules.
     *
     * @return array{body: string, served: list<string>}|null Null when the backup has no such file for the site.
     */
    public static function proxied(Server $server, Site $site, bool $proxyOnly = true): ?array
    {
        $path = self::path($server);

        if (! is_file($path)) {
            return null;
        }

        $read = fn (string $file): string => Process::run(['tar', '-xzOf', $path, "./etc/nginx/{$file}"])->output();
        $included = fn (string $vhost): ?string => preg_match('#include\s+(forge-conf/\d+/site\.conf);#', $vhost, $found) === 1 ? $found[1] : null;

        $file = $included($read("sites-available/{$site->domain}"));
        $body = $file === null ? '' : $read($file);

        if (trim($body) === '' || ($proxyOnly && ! str_contains($body, 'proxy_pass'))) {
            return null;
        }

        $body = (string) preg_replace([
            '/^[ \t]*include\s+forge-conf\/[^;]*;[ \t]*\n?/m',
            '/^[ \t]*(access_log|error_log|index|root|server_tokens)\s[^;]*;[ \t]*\n?/m',
            // How TLS is spoken is said once, by the new vhost; Forge's lines name files the new server does not have.
            '/^[ \t]*ssl_\w+\s[^;]*;[ \t]*\n?/m',
            '/^[ \t]*location\s+~\s+\/\\\.\(\?!well-known\)\.\*\s*\{[^}]*\}[ \t]*\n?/m',
        ], '', $body);

        return [
            'body' => trim($body),
            'served' => array_values(array_filter($site->additional_domains ?? [], fn (string $alias) => $included($read("sites-available/{$alias}")) === $file)),
        ];
    }

    /**
     * The same for a PHP site whose vhost holds rules somebody wrote: caches, locations of its own, rewrites. The
     * body is taken over and made to fit the new server: PHP goes to the pool of the site, what Forge's own include
     * set is said outright, paths name where things are now, and locations that are no longer needed are left out.
     *
     * @param  array<string, string>  $paths  Old path => new path, the longest first.
     * @param  list<string>  $omit  A location that holds one of these strings is left out.
     * @return array{body: string, served: list<string>, omitted: list<string>}|null
     */
    public static function custom(Server $server, Site $site, string $socket, array $paths, array $omit = []): ?array
    {
        $vhost = self::proxied($server, $site, proxyOnly: false);

        if ($vhost === null) {
            return null;
        }

        [$body, $omitted] = self::withoutLocations($vhost['body'], $omit);

        $forgeDefaults = preg_match('/^[ \t]*include\s+forge_fastcgi_defaults;/m', $body) === 1;
        $body = (string) preg_replace('/^[ \t]*include\s+forge_fastcgi_defaults;[ \t]*\n?/m', '', $body);
        $body = (string) preg_replace('/fastcgi_pass\s+unix:[^;]+;/', "fastcgi_pass unix:{$socket};", $body);

        // Forge's fastcgi_params names the script; the one of a stock web server does not.
        if (! str_contains($body, 'SCRIPT_FILENAME')) {
            $said = '    fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;'."\n".'    fastcgi_param DOCUMENT_ROOT $realpath_root;'
                .($forgeDefaults ? "\n".'    fastcgi_buffers 32 32k;'."\n".'    fastcgi_buffer_size 64k;' : '');
            $body = (string) preg_replace('/^([ \t]*)include\s+fastcgi_params;[ \t]*$/m', '$0'."\n".$said, $body);
        }

        // The directory index is taken out of a vhost that only passes requests on; a PHP site needs it.
        $body = "index index.html index.htm index.php;\ncharset utf-8;\n".preg_replace('/^[ \t]*charset\s[^;]*;[ \t]*\n?/m', '', $body);

        return ['body' => trim(str_replace(array_keys($paths), array_values($paths), $body)), 'served' => $vhost['served'], 'omitted' => $omitted];
    }

    /**
     * Take the location blocks out of a body that hold one of the given strings.
     *
     * @param  list<string>  $needles
     * @return array{0: string, 1: list<string>} The body, and the locations that were left out.
     */
    public static function withoutLocations(string $body, array $needles): array
    {
        $needles = array_values(array_filter($needles, fn (string $needle) => trim($needle) !== ''));
        $omitted = [];
        $offset = 0;

        while ($needles !== [] && preg_match('/^[ \t]*location\s+([^{]+?)\s*\{/m', $body, $found, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $found[0][1];
            $depth = 0;
            $end = null;

            for ($i = $start + strlen($found[0][0]) - 1, $length = strlen($body); $i < $length; $i++) {
                $depth += $body[$i] === '{' ? 1 : ($body[$i] === '}' ? -1 : 0);

                if ($depth === 0) {
                    $end = $i + 1;
                    break;
                }
            }

            if ($end === null) {
                break;
            }

            $block = substr($body, $start, $end - $start);

            if (collect($needles)->contains(fn (string $needle) => str_contains($block, $needle))) {
                $omitted[] = trim($found[1][0]);
                // The comment that stood right above the location said what it was for, and goes with it.
                $before = (string) preg_replace('/(^[ \t]*#[^\n]*\n)+\z/m', '', substr($body, 0, $start));
                $body = $before.ltrim(substr($body, $end), "\n");
                $offset = strlen($before);
            } else {
                $offset = $end;
            }
        }

        return [$body, $omitted];
    }

    /**
     * The certificate a site had on the server, from the backup, when it can still serve the site: it is valid for
     * some days to come and covers every hostname of the site.
     *
     * @return array{fullchain: string, privkey: string, expires: Carbon}|null
     */
    public static function certificate(Server $server, Site $site, ?array $hostnames = null): ?array
    {
        $path = self::path($server);

        if (! is_file($path)) {
            return null;
        }

        $read = fn (string $file): string => Process::run(['tar', '-xzOf', $path, "./sites/{$site->domain}/certificate/{$file}"])->output();
        [$fullchain, $privkey] = [$read('fullchain.pem'), $read('privkey.pem')];
        $parsed = str_contains($fullchain, 'BEGIN CERTIFICATE') ? openssl_x509_parse($fullchain) : false;

        if ($parsed === false || ! str_contains($privkey, 'PRIVATE KEY') || ! openssl_x509_check_private_key($fullchain, $privkey)) {
            return null;
        }

        $expires = Carbon::createFromTimestamp($parsed['validTo_time_t']);
        $names = array_map(fn (string $name) => Str::after(trim($name), 'DNS:'), explode(',', $parsed['extensions']['subjectAltName'] ?? ''));

        if ($expires->lt(now()->addDays(3)) || array_diff($hostnames ?? $site->hostnames(), $names) !== []) {
            return null;
        }

        return ['fullchain' => $fullchain, 'privkey' => $privkey, 'expires' => $expires];
    }

    /**
     * Make sure the backup of a server is on this machine and readable, and describe what is in it.
     */
    public static function verify(Server $server): string
    {
        $path = self::path($server);

        if (! is_file($path) || filesize($path) < 100) {
            throw new StepBlocked("The configuration backup of {$server->name} is not on this machine yet. Run the commands of the step \"Back up the server configuration\"; they save it to {$path}.");
        }

        $listing = Process::run(['tar', '-tzf', $path]);

        if ($listing->failed()) {
            throw new StepBlocked("The configuration backup at {$path} cannot be read. Run the backup commands again.");
        }

        $files = str($listing->output())->explode("\n")
            ->map(fn (string $file) => Str::after($file, './'))
            ->filter(fn (string $file) => $file !== '' && ! str_ends_with($file, '/') && ! str_starts_with(basename($file), '._'))
            ->values();

        if (! $files->contains(fn (string $file) => str_starts_with($file, 'etc/'))) {
            throw new StepBlocked("The configuration backup at {$path} holds no configuration files. Check the output of the backup commands and run them again.");
        }

        $sites = $files->filter(fn (string $file) => str_starts_with($file, 'sites/'))->map(fn (string $file) => explode('/', $file)[1])->unique()->count();

        return sprintf(
            "Backup saved at %s (%s, %d files).\n%d configuration files, %d reports of settings in effect, %d sites, %d of them with their certificate.",
            $path,
            bytes(filesize($path)),
            $files->count(),
            $files->filter(fn (string $file) => str_starts_with($file, 'etc/'))->count(),
            $files->filter(fn (string $file) => str_starts_with($file, 'runtime/'))->count(),
            $sites,
            $files->filter(fn (string $file) => str_ends_with($file, '/certificate/privkey.pem'))->count(),
        );
    }
}
