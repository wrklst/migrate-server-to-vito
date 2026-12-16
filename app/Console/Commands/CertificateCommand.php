<?php

namespace App\Console\Commands;

use App\Enums\Panel;
use App\Models\Site;
use App\Services\DnsRenewal;
use App\Services\VitoSiteSetup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use InvalidArgumentException;

#[Signature('migrator:certificate
    {domain : A site on a Vito server whose vhost was written by the migrator}
    {--drop-delegation : Delete a CNAME that hands the DNS challenge to somebody else, such as the one Forge sets for its own renewals}
    {--auto : Have the server renew the certificate by itself from now on. Adds an NS record for the name of the challenge at bunny.net}
    {--staging : Ask the test environment of Let\'s Encrypt; browsers do not trust what it issues}')]
#[Description('Issue the certificate of a site again through DNS. Needed for a site that answers for every name below its domain: such a certificate is not renewed by the web server.')]
class CertificateCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $site = Site::query()->where('domain', (string) $this->argument('domain'))->first()
            ?? throw new InvalidArgumentException("No site {$this->argument('domain')} in the inventory.");
        $server = $site->currentServer;

        if ($server?->panel !== Panel::Vito) {
            throw new InvalidArgumentException("{$site->domain} is not on a Vito server.");
        }

        set_time_limit(0);

        if ($this->option('auto')) {
            return ['site' => $site->domain, 'server' => $server->name, 'done' => app(DnsRenewal::class)->install($site, $server)];
        }

        if (app(DnsRenewal::class)->isInstalled($site, $server)) {
            throw new InvalidArgumentException("The server renews the certificate of {$site->domain} by itself. There is nothing to do by hand.");
        }

        return ['site' => $site->domain, 'server' => $server->name, 'done' => app(VitoSiteSetup::class)->renewThroughDns($site, $server, (bool) $this->option('drop-delegation'), (bool) $this->option('staging'))];
    }
}
