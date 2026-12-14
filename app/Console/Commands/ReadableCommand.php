<?php

namespace App\Console\Commands;

use App\Enums\Panel;
use App\Models\Server;
use App\Models\Site;
use App\Services\TransferScript;
use App\Services\VitoSiteSetup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('migrator:readable
    {server? : A server on Vito; without it every server on Vito}')]
#[Description('What the web server of a Vito server cannot read below the web roots of its sites, and would answer "forbidden" for. Read-only.')]
class ReadableCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $servers = $this->argument('server')
            ? collect([$this->server((string) $this->argument('server'))])
            : Server::query()->where('panel', Panel::Vito)->where('is_demo', false)->orderBy('name')->get();
        $setup = app(VitoSiteSetup::class);
        $found = [];
        $checked = 0;

        foreach ($servers as $server) {
            foreach (Site::query()->where('current_server_id', $server->id)->orderBy('domain')->get() as $site) {
                $base = TransferScript::sitePath(Panel::Vito, $site);
                // A site that is deployed in releases answers from the live one.
                $paths = rescue(fn () => $setup->unreadable($server, "\$([ -d {$base}/.deploy/current ] && echo {$base}/.deploy/current || echo {$base})".rtrim('/'.trim((string) $site->public_folder, '/'), '/')), null, report: false);
                $checked++;

                if ($paths === null) {
                    $found[] = ['server' => $server->name, 'site' => $site->domain, 'error' => 'The server could not be asked.'];
                } elseif ($paths !== []) {
                    $found[] = ['server' => $server->name, 'site' => $site->domain, 'unreadable' => $paths];
                }
            }
        }

        return ['sites_checked' => $checked, 'sites_with_unreadable_paths' => count(array_filter($found, fn (array $entry) => isset($entry['unreadable']))), 'found' => $found];
    }
}
