<?php

namespace App\Services\Assistant;

use App\Enums\Mode;
use App\Enums\Provider;
use App\Models\Connection;

/**
 * What every client gets, whichever program it is: the environment of a login shell and the words about where it runs.
 */
final class Environment
{
    public static function home(): string
    {
        return rtrim((string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? posix_getpwuid(posix_geteuid())['dir'] ?? '')), '/');
    }

    /**
     * Herd's PHP passes almost no environment on; the program and the commands it runs need a PATH, a HOME and the
     * SSH agent to log in to servers.
     *
     * @return array<string, string>
     */
    public static function variables(): array
    {
        $home = self::home();
        $variables = [
            'HOME' => $home,
            'USER' => get_current_user(),
            'LANG' => getenv('LANG') ?: 'en_US.UTF-8',
            'PATH' => implode(':', array_unique(array_filter([
                "{$home}/.local/bin", "{$home}/Library/Application Support/Herd/bin", dirname(PHP_BINARY), self::node($home),
                '/opt/homebrew/bin', '/usr/local/bin', '/usr/bin', '/bin', '/usr/sbin', '/sbin',
            ]))),
        ];

        $agent = getenv('SSH_AUTH_SOCK') ?: trim((string) @shell_exec('launchctl getenv SSH_AUTH_SOCK 2>/dev/null'));

        if ($agent !== '') {
            $variables['SSH_AUTH_SOCK'] = $agent;
        }

        return $variables;
    }

    /**
     * Node and npm, for building the front end: Herd installs them through its own nvm, which a shell finds through
     * its profile and this process does not. The default version of that nvm, or else its newest.
     */
    private static function node(string $home): ?string
    {
        $nvm = "{$home}/Library/Application Support/Herd/config/nvm";
        $default = trim((string) @file_get_contents("{$nvm}/alias/default"));
        $versions = glob("{$nvm}/versions/node/v*/bin", GLOB_ONLYDIR) ?: [];
        usort($versions, 'version_compare');

        foreach (array_filter([$default !== '' ? "{$nvm}/versions/node/".(str_starts_with($default, 'v') ? $default : "v{$default}").'/bin' : null, end($versions) ?: null]) as $bin) {
            if (is_executable("{$bin}/node")) {
                return $bin;
            }
        }

        return null;
    }

    /**
     * What the program is told on top of the instructions it reads from the project itself: what the user is
     * talking about. In admin mode that is their Vito and its servers, not the code of this tool.
     */
    public static function systemPrompt(): string
    {
        $vito = rtrim((string) Connection::for(Provider::Vito)->value('url'), '/') ?: 'not connected yet';

        $context = Mode::current() === Mode::Admin
            ? [
                "You are the administrator's assistant for their self-hosted VitoDeploy ({$vito}), which manages their",
                'servers and sites. Everything the user asks is about that Vito, its servers, sites, deployments, backups',
                'and updates, unless they clearly ask about the code of this tool. "Is there anything to do?" means: what',
                'needs attention in Vito. Answer such questions by running `php artisan admin:status` first (it is allowed',
                'without asking); for a site, `php artisan admin:sites <domain>`. The other admin:* commands, the Vito',
                'API and SSH to the servers (ssh vito@<ip>) are how you act; AGENTS.md describes them under',
                '"Operating Vito in admin mode", and AGENTS.local.md holds what is known about this installation.',
                'Read those files when you are about to change something, not to answer a question.',
            ]
            : [
                'You are the assistant for migrating servers from SpinupWP and Laravel Forge to VitoDeploy with this tool.',
                'Everything the user asks is about that migration unless they clearly ask about the code of this tool.',
                'Start with `php artisan migrator:status` (allowed without asking); AGENTS.md under "Operating the',
                'migrator" describes the commands and the plan, AGENTS.local.md the state of this installation.',
            ];

        return implode("\n", [
            ...$context,
            '',
            'You are running inside the web interface of this tool, not in a terminal: the user reads your text, sees',
            'your tool calls and answers permission prompts in the browser. Keep answers short; use Markdown.',
            'The rules of AGENTS.md on what needs the user\'s word (DNS, deleting, destructive steps, taking sites',
            'offline) hold here exactly as in a terminal.',
            '',
            'Only when the user asks you to change this tool itself: you may work on its code as in a terminal, run',
            'the tests (php artisan test), the code style (vendor/bin/pint), the build (npm run build) and',
            'php artisan migrate. Commit and push only when the user asks for it, and never with failing tests.',
            '',
            'Answer in the language of the user\'s message.',
        ]);
    }

    /**
     * Read-only commands of the current mode that run without asking, so a question about the state is answered at
     * once. Everything that changes something is still asked for.
     *
     * @return list<string>
     */
    public static function readOnlyCommands(): array
    {
        return Mode::current() === Mode::Admin
            ? ['php artisan admin:status', 'php artisan admin:sites']
            : ['php artisan migrator:status', 'php artisan migrator:inventory'];
    }
}
