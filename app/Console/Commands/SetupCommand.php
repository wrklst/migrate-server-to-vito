<?php

namespace App\Console\Commands;

use App\Enums\SetupSupport;
use App\Models\SetupItem;
use App\Services\SetupAudit;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use InvalidArgumentException;

#[Signature('migrator:setup
    {--site= : Only the setup of this site}
    {--server= : Only the server-wide setup of this server}
    {--kind= : Only this kind of setup, such as page_cache}
    {--all : Include what is carried over, not only what is not}
    {--take-on : Take the selected open items on by hand, so they no longer stop the migration}
    {--reopen : Let the selected items stop the migration again}
    {--omit=* : With --site: leave locations of its vhost that hold this text out of the vhost on Vito, as no longer needed. An empty value takes every such decision back}')]
#[Description('What sites and servers are set up with, and what the migration does not carry over yet')]
class SetupCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $query = SetupItem::query()
            ->when($this->option('site'), fn ($query, $domain) => $query->where('site_id', $this->site($domain)->id))
            ->when($this->option('server'), fn ($query, $reference) => $query->whereNull('site_id')->where('server_id', $this->server($reference)->id))
            ->when($this->option('kind'), fn ($query, $kind) => $query->where('key', $kind));

        if ($this->option('take-on') || $this->option('reopen')) {
            if (! $this->option('site') && ! $this->option('server') && ! $this->option('kind')) {
                throw new InvalidArgumentException('Select what to change with --site, --server or --kind.');
            }

            $changed = (clone $query)->where('support', SetupSupport::Unsupported)
                ->when($this->option('take-on'), fn ($query) => $query->whereNull('acknowledged_at'), fn ($query) => $query->whereNotNull('acknowledged_at'))
                ->update(['acknowledged_at' => $this->option('take-on') ? now() : null]);
        }

        // A location of a vhost that is no longer needed is a decision of a person; the tool only carries it out.
        if ($this->option('omit') !== []) {
            if (! $this->option('site')) {
                throw new InvalidArgumentException('Say with --site whose vhost the locations are left out of.');
            }

            $vhost = SetupItem::query()->where('site_id', $this->site($this->option('site'))->id)->where('key', 'custom_vhost')->first()
                ?? throw new InvalidArgumentException('The vhost of this site has no rules of its own that could be left out.');
            $omit = array_values(array_filter(array_map('trim', $this->option('omit')), fn (string $text) => $text !== ''));
            $vhost->fill(['data' => [...($vhost->data ?? []), 'omit' => $omit], 'detail' => trim(explode("\n", (string) $vhost->detail)[0].($omit ? "\nLeft out, no longer needed: locations that name ".implode(', ', $omit).'.' : ''))])->save();
            $changed = ($changed ?? 0) + 1;
        }

        $items = $query->with(['site', 'server'])
            ->when(! $this->option('all'), fn ($query) => $query->where('support', SetupSupport::Unsupported))
            ->get();

        return array_filter([
            'changed' => $changed ?? null,
            'open' => $items->filter->isBlocking()->count(),
            'kinds' => $items->groupBy('key')->map(fn ($group, string $key) => [
                'label' => SetupAudit::CATALOG[$key]['label'] ?? $key,
                'what_happens' => SetupAudit::CATALOG[$key]['outcome'] ?? null,
                'carried_over' => $group->first()->support === SetupSupport::Automatic,
                'uses' => $group->map(fn (SetupItem $item) => array_filter([
                    'site' => $item->site?->domain,
                    'server' => $item->server->name,
                    'detail' => $item->detail,
                    'state' => match (true) {
                        $item->support === SetupSupport::Automatic => null,
                        $item->support === SetupSupport::Manual => 'done by hand as a step of the plan',
                        default => $item->isBlocking() ? 'open' : 'taken on by hand',
                    },
                ], fn (mixed $value) => $value !== null))->values()->all(),
            ])->all(),
        ], fn (mixed $value) => $value !== null);
    }
}
