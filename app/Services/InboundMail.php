<?php

namespace App\Services;

use App\Enums\Panel;
use App\Models\Server;
use App\Models\SetupItem;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * A Postfix that accepts mail from outside and hands it to an application, on a server that is rebuilt in
 * place. Its configuration is in /etc, which the rescue system copies whole; the programs it pipes mail to and
 * the mail that was still waiting are taken along with it.
 */
class InboundMail
{
    /**
     * @return array{hostname: ?string, domains: list<string>, programs: list<string>, packages: list<string>}|null
     */
    public static function of(Server $server): ?array
    {
        return SetupItem::query()->whereNull('site_id')->where('server_id', $server->id)->where('key', 'inbound_mail')->value('data');
    }

    /**
     * The part of the program of the rescue system that copies what the mail server needs beyond /etc.
     *
     * @param  array<string, mixed>|null  $mail
     */
    public static function copyCommands(?array $mail): string
    {
        if ($mail === null) {
            return '';
        }

        return <<<'BASH'

        # Mail: programs Postfix hands mail to, and the mail that was accepted and not delivered yet.
        mkdir -p /mnt/volume/usr/local /mnt/volume/var/spool
        [ -d /mnt/old/usr/local/bin ] && rsync -a --delete /mnt/old/usr/local/bin/ /mnt/volume/usr/local/bin/
        if [ -d /mnt/old/var/spool/postfix ]; then
            mkdir -p /mnt/volume/var/spool/postfix
            for queue in maildrop incoming active deferred hold; do
                [ -d "/mnt/old/var/spool/postfix/$queue" ] && rsync -a --numeric-ids --delete "/mnt/old/var/spool/postfix/$queue/" "/mnt/volume/var/spool/postfix/$queue/"
            done
            echo "MAIL waiting=$(find /mnt/volume/var/spool/postfix -type f | wc -l)"
        fi
        BASH;
    }

    /**
     * Install Postfix on the rebuilt server and give it the configuration of the old one.
     *
     * @param  array{hostname: ?string, domains: list<string>, programs: list<string>, packages: list<string>}  $mail
     * @return list<string>
     */
    public function restore(Server $target, array $mail): array
    {
        $mount = VolumeTransfer::MOUNT;
        $packages = implode(' ', array_filter($mail['packages'], fn (string $package) => preg_match('/^[a-z0-9.+-]+$/', $package) === 1)) ?: 'postfix';
        $programs = implode(' ', array_map(escapeshellarg(...), $mail['programs']));

        $script = <<<BASH
        set -euo pipefail
        export DEBIAN_FRONTEND=noninteractive
        M={$mount}
        [ -f \$M/etc/postfix/main.cf ] || { echo "The volume holds no Postfix configuration."; exit 1; }

        if [ ! -f /var/lib/vito-migrator/mail ]; then
            debconf-set-selections <<< "postfix postfix/main_mailer_type select No configuration" 2>/dev/null || true
            apt-get update -q > /dev/null
            apt-get install -y -q {$packages} > /dev/null
            systemctl stop postfix 2>/dev/null || true

            # The configuration, without the files that describe the package itself and without compiled tables.
            rsync -a --exclude=dynamicmaps.cf --exclude=dynamicmaps.cf.d --exclude=postfix-files --exclude=postfix-files.d --exclude=postfix-script --exclude=post-install --exclude=makedefs.out --exclude='*.proto' --exclude='*.db' --exclude='*.lmdb' \$M/etc/postfix/ /etc/postfix/
            for file in mailname aliases mta-sts-daemon.yml; do [ -f "\$M/etc/\$file" ] && cp -p "\$M/etc/\$file" "/etc/\$file"; done

            for program in {$programs}; do
                [ -e "\$program" ] && continue
                if [ -f "\$M\$program" ]; then install -D -m 755 "\$M\$program" "\$program"; echo "PROGRAM \$program"; else echo "MISSING \$program"; fi
            done

            # A newer Postfix may come without the table formats the old one used.
            if ! postconf -m | grep -qx hash; then sed -i -E 's/\\b(hash|btree):/lmdb:/g' /etc/postfix/main.cf; echo "TABLES lmdb"; fi
            for table in \$(postconf -n | grep -oE '(hash|lmdb|btree|cdb):/[^ ,]+' | sort -u); do
                file=\${table#*:}
                [ -f "\$file" ] || continue
                if [ "\$file" = /etc/aliases ]; then newaliases; else postmap "\$table"; fi
            done

            # Mail that the old server had accepted and not delivered. It is queued again under new names.
            WAITING=0
            if [ -d \$M/var/spool/postfix ]; then
                for queue in maildrop incoming active deferred hold; do
                    [ -d "\$M/var/spool/postfix/\$queue" ] && rsync -a "\$M/var/spool/postfix/\$queue/" "/var/spool/postfix/\$queue/"
                done
                WAITING=\$(find \$M/var/spool/postfix -type f | wc -l | tr -d ' ')
            fi
            postfix set-permissions > /dev/null 2>&1 || true
            postfix check
            [ "\$WAITING" -gt 0 ] && { postsuper -s > /dev/null 2>&1; postsuper -r ALL > /dev/null 2>&1 || true; }
            install -d -m 700 /var/lib/vito-migrator && echo "\$WAITING" > /var/lib/vito-migrator/mail
        fi

        systemctl enable postfix > /dev/null 2>&1
        systemctl restart postfix
        systemctl list-unit-files postfix-mta-sts-resolver.service > /dev/null 2>&1 && systemctl enable --now postfix-mta-sts-resolver > /dev/null 2>&1 || true
        sleep 2
        ss -tlnH | grep -qE ':25[[:space:]]' && echo "LISTENING" || echo "SILENT"
        echo "WAITING \$(cat /var/lib/vito-migrator/mail)"
        echo "HOSTNAME \$(postconf -h myhostname)"
        BASH;

        $output = Process::timeout(900)->input($script)->run(
            "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 -p {$target->ssh_port} ".TransferScript::loginUser(Panel::Vito)."@{$target->ip_address} 'sudo bash -s'"
        )->throw()->output();

        if (! str_contains($output, 'LISTENING')) {
            throw new RuntimeException("Postfix does not listen on port 25 on {$target->name} after its configuration was put back.");
        }

        preg_match('/^WAITING (\d+)$/m', $output, $waiting);
        preg_match('/^HOSTNAME (\S+)$/m', $output, $hostname);
        preg_match_all('/^MISSING (\S+)$/m', $output, $missing);
        preg_match_all('/^PROGRAM (\S+)$/m', $output, $installed);

        return array_values(array_filter([
            'Mail: Postfix accepts mail for '.implode(', ', $mail['domains']).' again as '.($hostname[1] ?? '?').', with the configuration of the old server.',
            $installed[1] ? 'Mail: '.implode(', ', $installed[1]).' is in place again.' : null,
            ((int) ($waiting[1] ?? 0)) > 0 ? "Mail: {$waiting[1]} messages that were waiting on the old server are queued again." : null,
            str_contains($output, 'TABLES lmdb') ? 'Mail: the lookup tables were rebuilt in the format this Postfix reads (lmdb).' : null,
            ...array_map(fn (string $program) => "! Mail: {$program}, which Postfix hands mail to, was not on the volume. Install it by hand.", $missing[1]),
        ]));
    }
}
