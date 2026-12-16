<?php

namespace App\Services;

use App\Enums\Panel;
use App\Enums\Provider;
use App\Exceptions\StepBlocked;
use App\Models\DnsRecord;
use App\Models\Server;
use App\Models\Site;
use App\Services\Clients\BunnyClient;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Lets a server renew a certificate by itself that Let's Encrypt only gives out through DNS, such as one for every
 * name below a domain.
 *
 * The server needs no key of the DNS provider for that. One NS record hands the name of the challenge, and nothing
 * else, to the server, and certbot answers for it with a DNS server of its own. That one runs, and its port is open
 * in the firewall, only while a certificate is being renewed.
 */
class DnsRenewal
{
    /**
     * @return list<string> What was done.
     */
    public function install(Site $site, Server $server): array
    {
        $record = DnsRecord::query()->where('provider', 'bunny')->where('fqdn', $site->domain)->get()->first(fn (DnsRecord $record) => Dns::isAuthoritative('bunny', $record->zone_domain))
            ?? throw new StepBlocked("The zone of {$site->domain} is not served by a connected bunny.net account. Renewal on the server is built for bunny.net.");

        if ($record->type !== 'A' || $record->value !== $server->ip_address) {
            throw new StepBlocked("{$site->domain} does not lead to {$server->name} by an A record, so questions about its certificate would not arrive there.");
        }

        $client = Dns::client(Provider::Bunny);
        assert($client instanceof BunnyClient);

        $this->root($server, 'command -v certbot > /dev/null && command -v ufw > /dev/null && [ -f /etc/letsencrypt/renewal/'.$site->domain.'.conf ] || { echo "certbot has no certificate of this site, or there is no ufw" >&2; exit 1; }'
            ."\nDEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l apt-get install -y python3-certbot-dns-standalone > /dev/null");

        $challenge = "_acme-challenge.{$site->domain}";
        $created = $client->delegate($challenge, $site->domain);

        try {
            $this->root($server, self::script($site->domain, $record->zone_domain, $server->ip_address));
        } catch (Throwable $exception) {
            // What was there before goes on working only without the delegation.
            if ($created !== null) {
                $client->deleteRecord($created);
            }

            throw new StepBlocked("The rehearsal of the renewal failed, so nothing was changed: {$exception->getMessage()}", previous: $exception);
        }

        return [
            $created === null ? "{$challenge} was handed to the server already." : "{$challenge} is handed to the server by an NS record at bunny.net.",
            "A rehearsal with the test environment of Let's Encrypt went through. The server renews the certificate of {$site->domain} by itself from now on, without any key.",
        ];
    }

    /**
     * Whether the server renews the certificate by itself already.
     */
    public function isInstalled(Site $site, Server $server): bool
    {
        return trim($this->root($server, "grep -qs '^authenticator = dns-standalone' /etc/letsencrypt/renewal/{$site->domain}.conf && echo yes || echo no")) === 'yes';
    }

    /**
     * Wait for the delegation, then have certbot change its settings; it only does after a rehearsal that went through.
     */
    public static function script(string $domain, string $zone, string $address): string
    {
        return <<<BASH
        shown() { local servers server; servers=\$(dig +short NS {$zone}); [ -n "\$servers" ] || return 1; for server in \$servers; do dig +norecurse +time=3 +tries=1 NS _acme-challenge.{$domain} "@\$server" | grep -qE '^_acme-challenge.*[[:space:]]NS[[:space:]]' || return 1; done; }
        for i in \$(seq 1 60); do shown && break; sleep 5; done
        shown || { echo 'The nameservers do not show the NS record after five minutes.' >&2; exit 1; }
        sleep 10
        certbot reconfigure --cert-name {$domain} --authenticator dns-standalone --dns-standalone-address {$address} --dns-standalone-ipv6-address ::1 --dns-standalone-propagation-seconds 5 \
            --pre-hook 'ufw allow to {$address} port 53 > /dev/null' --post-hook 'ufw delete allow to {$address} port 53 > /dev/null' --non-interactive >&2 || exit 1
        grep -q '^authenticator = dns-standalone' /etc/letsencrypt/renewal/{$domain}.conf
        BASH;
    }

    private function root(Server $server, string $script): string
    {
        $result = Process::timeout(900)->input($script)
            ->run("ssh -o BatchMode=yes -o ConnectTimeout=15 -p {$server->ssh_port} ".TransferScript::loginUser(Panel::Vito)."@{$server->ip_address} 'sudo bash -s'");

        return $result->successful() ? $result->output() : throw new RuntimeException(Str::limit(trim(Str::substr($result->errorOutput(), -600)), 600) ?: 'The server did not answer.');
    }
}
