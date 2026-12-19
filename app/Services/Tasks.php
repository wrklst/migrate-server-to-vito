<?php

namespace App\Services;

/**
 * What the assistant can be asked to do in admin mode, with a sentence to start from. The dashboard lists them;
 * AGENTS.md says how each is done and where the assistant has to ask first.
 */
class Tasks
{
    /**
     * @return list<array{title: string, summary: string, prompt: string, uses: string, asks: ?string}>
     */
    public static function all(): array
    {
        return [
            [
                'title' => 'Move a site to another server',
                'summary' => 'Creates the site on the new server, copies files and database, checks it there, then switches DNS',
                'prompt' => 'Move example.com from server-a to server-b',
                'uses' => 'admin:sites, Vito API, SSH',
                'asks' => 'before DNS changes and before the old copy is removed',
            ],
            [
                'title' => 'Create a site',
                'summary' => 'WordPress, Laravel or PHP, with its own user, database and certificate, backed up nightly',
                'prompt' => 'Create a Laravel site app.example.com on server-a from the repository org/app',
                'uses' => 'Vito API, admin:cron, admin:worker',
                'asks' => null,
            ],
            [
                'title' => 'Take a staging site live',
                'summary' => 'Moves new.example.com onto example.com: addresses in the database, password off, search engines on, redirects',
                'prompt' => 'Take new.example.com live on example.com and remove the password',
                'uses' => 'SSH, WP-CLI, nginx, certbot',
                'asks' => 'before the old site is deleted',
            ],
            [
                'title' => 'Deploy, or find out why a deployment failed',
                'summary' => 'Starts a deployment and waits for it; reads the log when it fails and says what broke',
                'prompt' => 'Deploy support.example.com',
                'uses' => 'admin:deploy',
                'asks' => null,
            ],
            [
                'title' => 'Check what a Laravel site needs',
                'summary' => 'Scheduler, queue worker, Horizon, Reverb and SSR, read from its configuration and compared with Vito',
                'prompt' => 'Check that every Laravel site has its scheduler and workers',
                'uses' => 'admin:sites, admin:cron, admin:worker',
                'asks' => 'before adding what is missing',
            ],
            [
                'title' => 'Add a domain, alias or redirect',
                'summary' => 'www and other names for a site, with the certificate extended and the redirect to the main address',
                'prompt' => 'Make www.example.com redirect to example.com',
                'uses' => 'nginx, certbot, DNS at bunny.net or Cloudflare',
                'asks' => 'before DNS changes',
            ],
            [
                'title' => 'Find out why a site fails',
                'summary' => 'A 500, a 502 or a redirect to the wrong place: logs of nginx, PHP and the application, read on the server',
                'prompt' => 'example.com answers 502, find out why',
                'uses' => 'SSH, logs',
                'asks' => 'before changing anything on the live site',
            ],
            [
                'title' => 'Look after WordPress',
                'summary' => 'Updates, broken image sizes and images without a file, on one site or all of them',
                'prompt' => 'Install the waiting WordPress updates',
                'uses' => 'WordPress Overview in Vito, WP-CLI',
                'asks' => null,
            ],
        ];
    }
}
