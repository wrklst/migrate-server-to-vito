<?php

namespace App\Services;

use App\Enums\Panel;
use App\Exceptions\StepBlocked;
use App\Models\DnsRecord;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Facades\Process;

/**
 * Lets a server renew a certificate by itself that Let's Encrypt only gives out through DNS, such as one for every
 * name below a domain.
 *
 * The server needs a key of bunny.net for that. The key of the account could do anything there, so it is not used:
 * the program on the server only takes a key that bunny.net limited, and it is typed in on the server, where only root
 * reads it. This machine never sees it.
 */
class DnsRenewal
{
    /**
     * Put the program on the server. It does nothing before somebody gave it a key.
     *
     * @return array{program: string, zone: string, command: string, allowed_ip: string}
     */
    public function install(Site $site, Server $server): array
    {
        $record = DnsRecord::query()->where('provider', 'bunny')->where('fqdn', $site->domain)->get()->first(fn (DnsRecord $record) => Dns::isAuthoritative('bunny', $record->zone_domain))
            ?? throw new StepBlocked("The zone of {$site->domain} is not served by a connected bunny.net account. Renewal on the server is built for bunny.net.");
        $program = "/usr/local/sbin/vito-dns-renewal-{$site->domain}";
        $login = TransferScript::loginUser(Panel::Vito);

        Process::timeout(60)->input("cat > {$program}.new <<'PROGRAM'\n".self::program($site->domain, (string) $record->zone_id, $record->zone_domain)."\nPROGRAM\nbash -n {$program}.new && chmod 700 {$program}.new && chown root:root {$program}.new && mv {$program}.new {$program}")
            ->run("ssh -o BatchMode=yes -o ConnectTimeout=15 -p {$server->ssh_port} {$login}@{$server->ip_address} 'sudo bash -s'")->throw();

        return [
            'program' => $program,
            'zone' => $record->zone_domain,
            'allowed_ip' => $server->ip_address,
            'command' => 'ssh -t '.($server->ssh_port === 22 ? '' : "-p {$server->ssh_port} ")."{$login}@{$server->ip_address} sudo {$program} key",
        ];
    }

    public static function program(string $domain, string $zone, string $zoneDomain): string
    {
        return strtr(<<<'BASH'
        #!/bin/bash
        # Written by the Vito migrator: renews the certificate of __DOMAIN__ through DNS at bunny.net.
        #   key      ask for the API key, try it, and have certbot renew with it from then on
        #   auth     called by certbot: publish the answer to a challenge and wait until every nameserver has it
        #   cleanup  called by certbot: take the answer away again
        set -uo pipefail
        ZONE=__ZONE__
        ZONE_DOMAIN=__ZONE_DOMAIN__
        KEY_FILE=${VITO_DNS_KEY_FILE:-/etc/letsencrypt/bunny-__DOMAIN__.key}
        API=https://api.bunny.net/dnszone/$ZONE

        # Over IPv4, the address the key is limited to. The key goes through a file descriptor, so no list of processes shows it.
        api() { curl -4 -sS --fail --max-time 30 -H @<(printf 'AccessKey: %s\n' "$KEY") -H 'Content-Type: application/json' "$@"; }
        load() { KEY=$(cat "$KEY_FILE" 2> /dev/null); [ -n "$KEY" ] || { echo "No key yet. Run: sudo $0 key" >&2; exit 1; }; }
        name() { local full="_acme-challenge.$CERTBOT_DOMAIN"; echo "${full%".$ZONE_DOMAIN"}"; }
        # The IDs of the TXT records with this name and this answer.
        records() { local zone; zone=$(api "$API") || return; NAME="$1" VALUE="$2" python3 -c 'import json,os,sys
        for r in json.load(sys.stdin).get("Records") or []:
            if r["Type"] == 3 and r["Name"] == os.environ["NAME"] and r["Value"] == os.environ["VALUE"]: print(r["Id"])' <<< "$zone"; }

        case "${1:-}" in
        key)
            read -rsp 'bunny.net API key (nothing is shown while you type or paste): ' KEY; echo
            case "$KEY" in bnyscpd_*) ;; *) echo 'That is not a scoped API key (those start with bnyscpd_). The key of the whole account does not belong on a server.'; exit 1 ;; esac
            printf '%s' "$KEY" | grep -qE '^[A-Za-z0-9_-]+$' || { echo 'The key holds characters a key does not have.'; exit 1; }
            api "$API" 2> /dev/null | grep -q "\"Domain\":\"$ZONE_DOMAIN\"" || { echo "bunny.net does not let this key at the zone $ZONE_DOMAIN from here. It needs the permission DnsZone.Update on that zone, and if addresses are allowed, the IPv4 address of this server."; exit 1; }
            OLD=$(cat "$KEY_FILE" 2> /dev/null)
            ( umask 077; printf '%s' "$KEY" > "$KEY_FILE" )
            echo 'The key works. Now a rehearsal of the renewal with the test environment of Let'"'"'s Encrypt; it takes a few minutes.'
            if certbot reconfigure --cert-name __DOMAIN__ --manual-auth-hook "$0 auth" --manual-cleanup-hook "$0 cleanup" --non-interactive; then
                echo; echo 'Done: the certificate of __DOMAIN__ renews by itself from now on.'
            else
                if [ -n "$OLD" ]; then ( umask 077; printf '%s' "$OLD" > "$KEY_FILE" ); else rm -f "$KEY_FILE"; fi
                echo; echo 'The rehearsal failed, so nothing was changed. The reason is above and in /var/log/letsencrypt/letsencrypt.log.'; exit 1
            fi
            ;;
        auth)
            load; N=$(name)
            api -X PUT "$API/records" -d "{\"Type\":3,\"Name\":\"$N\",\"Value\":\"$CERTBOT_VALIDATION\",\"Ttl\":15}" > /dev/null || { echo "The record $N could not be made at bunny.net." >&2; exit 1; }
            SERVERS=$(dig +short NS "$ZONE_DOMAIN")
            for i in $(seq 1 60); do
                MISSING=0
                for server in $SERVERS; do grep -qF "\"$CERTBOT_VALIDATION\"" <<< "$(dig +short +time=3 +tries=1 TXT "_acme-challenge.$CERTBOT_DOMAIN" "@$server")" || MISSING=1; done
                [ "$MISSING" = 0 ] && [ -n "$SERVERS" ] && { sleep 10; exit 0; }
                sleep 5
            done
            echo "The nameservers of $ZONE_DOMAIN do not show the record after five minutes." >&2; exit 1
            ;;
        cleanup)
            load
            for id in $(records "$(name)" "$CERTBOT_VALIDATION"); do api -X DELETE "$API/records/$id" > /dev/null; done
            ;;
        *) echo "Usage: sudo $0 key"; exit 1 ;;
        esac
        BASH, ['__DOMAIN__' => $domain, '__ZONE_DOMAIN__' => $zoneDomain, '__ZONE__' => $zone]);
    }
}
