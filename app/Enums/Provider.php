<?php

namespace App\Enums;

enum Provider: string
{
    case SpinupWp = 'spinupwp';
    case Forge = 'forge';
    case Hetzner = 'hetzner';
    case Bunny = 'bunny';
    case Cloudflare = 'cloudflare';
    case Vito = 'vito';

    public function label(): string
    {
        return match ($this) {
            self::SpinupWp => 'SpinupWP',
            self::Forge => 'Laravel Forge',
            self::Hetzner => 'Hetzner Cloud',
            self::Bunny => 'bunny.net DNS',
            self::Cloudflare => 'Cloudflare DNS',
            self::Vito => 'Vito',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SpinupWp => 'Source of the server and site inventory. Used to stage sites on another SpinupWP server and to remove emptied servers.',
            self::Forge => 'Second source of servers and sites. All organizations the token can see are read. Emptied servers are archived in Forge, never deleted, because deleting would destroy the machine at Hetzner.',
            self::Hetzner => 'Used to snapshot and rebuild emptied servers with a fresh Ubuntu image. A token covers one Hetzner Cloud project, so add one for every project that holds servers.',
            self::Bunny => 'Used to read DNS zones and to repoint A/AAAA records when a site moves. Connect it if you host zones here.',
            self::Cloudflare => 'The same for zones hosted at Cloudflare. Add every Cloudflare account that holds domains of the sites; both DNS providers can be connected at once.',
            self::Vito => 'Your self-hosted Vito instance. Used to add rebuilt servers and to create sites and databases on them. The Vito project is picked per migration plan.',
        };
    }

    /**
     * The settings fields of the provider.
     *
     * @return list<array{key: string, label: string, type: string, secret?: bool, required?: bool, default?: string, help?: string, options?: array<string, string>}>
     */
    public function fields(): array
    {
        return match ($this) {
            self::SpinupWp => [
                ['key' => 'token', 'label' => 'API token', 'type' => 'password', 'secret' => true, 'required' => true, 'help' => 'Team or personal token with access to all servers that should be migrated.'],
                ['key' => 'ssh_user', 'label' => 'Sudo user for SSH', 'type' => 'text', 'default' => 'spinupwp', 'help' => 'The sudo user your key is authorized for on the SpinupWP servers. Site files are copied as the user of each site.'],
            ],
            self::Forge => [
                ['key' => 'token', 'label' => 'API token', 'type' => 'password', 'secret' => true, 'required' => true, 'help' => 'Token from your Forge account settings, with access to servers and sites.'],
                ['key' => 'ssh_user', 'label' => 'SSH user', 'type' => 'text', 'default' => 'forge', 'help' => 'The user your key is authorized for on the Forge servers.'],
            ],
            self::Hetzner => [
                ['key' => 'image', 'label' => 'Rebuild image', 'type' => 'select', 'default' => 'ubuntu-24.04', 'options' => ['ubuntu-24.04' => 'Ubuntu 24.04 LTS', 'ubuntu-26.04' => 'Ubuntu 26.04 LTS']],
            ],
            self::Bunny => [
            ],
            self::Cloudflare => [
            ],
            self::Vito => [
                ['key' => 'url', 'label' => 'Instance URL', 'type' => 'url', 'required' => true, 'help' => 'For example https://vito.example.com'],
                ['key' => 'token', 'label' => 'API key', 'type' => 'password', 'secret' => true, 'required' => true, 'help' => 'Read & write API key.'],
                ['key' => 'ssh_user', 'label' => 'SSH user on Vito servers', 'type' => 'text', 'default' => 'vito', 'help' => 'The user your own key is authorized for on servers managed by Vito. It needs sudo to put site files in place.'],
                ['key' => 'php_version', 'label' => 'PHP version on Vito servers', 'type' => 'text', 'default' => '8.5', 'help' => 'Installed on every rebuilt server; every site runs on it. Only a version your Vito offers and the Ubuntu release of the server has packages for.'],
                ['key' => 'backup_storage', 'label' => 'Storage provider for backups', 'type' => 'text', 'help' => 'ID or name of the storage provider in Vito that backups of the sites go to. Not needed when the project has only one. Backups need the plugin "Backup Policies" in Vito.'],
                ['key' => 'public_key', 'label' => 'Vito public SSH key', 'type' => 'textarea', 'help' => 'Shown in Vito when adding a custom server. It is put into the command that authorizes Vito on a rebuilt server.'],
            ],
        };
    }

    /**
     * Providers that can be connected with several accounts at once, each with its own token.
     */
    public function hasAccounts(): bool
    {
        return in_array($this, [self::Hetzner, self::Cloudflare, self::Bunny], true);
    }

    public function accountLabel(): string
    {
        return $this === self::Hetzner ? 'project' : 'account';
    }

    public function tokenHelp(): string
    {
        return match ($this) {
            self::Hetzner => 'Read & write token of that Hetzner Cloud project.',
            self::Cloudflare => 'API token with the permissions Zone: Read and DNS: Edit for the zones of that account.',
            self::Bunny => 'Account API key from the bunny.net dashboard.',
            default => '',
        };
    }

    /**
     * @return array<string, string>
     */
    public function defaults(): array
    {
        return collect($this->fields())
            ->filter(fn (array $field) => isset($field['default']))
            ->mapWithKeys(fn (array $field) => [$field['key'] => $field['default']])
            ->all();
    }
}
