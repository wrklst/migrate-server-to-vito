<?php

namespace App\Services\Assistant;

use App\Enums\Mode;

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
     * What the program is told on top of the instructions it reads from the project itself.
     */
    public static function systemPrompt(): string
    {
        $mode = Mode::current();

        return implode("\n", [
            'You are running inside the web interface of the Vito Migrator, not in a terminal. The user reads your text,',
            'sees your tool calls and answers permission prompts in the browser. Keep answers short; use Markdown.',
            "The tool is in {$mode->value} mode. Read AGENTS.md and, if it exists, AGENTS.local.md before acting: their rules",
            'on what needs the user\'s word (DNS, deleting, destructive steps) hold here exactly as in a terminal.',
            'This project is the tool itself, and you may work on its code as in a terminal: change it, run the tests',
            '(php artisan test), the code style (vendor/bin/pint) and the build (npm run build), and php artisan migrate',
            'for new migrations. The page shows the user your edits as diffs and the uncommitted changes next to the',
            'conversation. Commit and push only when the user asks for it, and never with failing tests.',
            'Answer in the language of the user\'s message.',
        ]);
    }
}
