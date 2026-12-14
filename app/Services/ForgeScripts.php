<?php

namespace App\Services;

use App\Models\Site;

/**
 * Rewrites what Forge runs for a site, its deploy script and its background processes, for the same site on a
 * Vito server: other paths, another PHP version, no Forge variables and no sudo for the site user.
 */
class ForgeScripts
{
    /**
     * The deploy script of a Forge site as a deployment script for Vito.
     *
     * Vito's script works in the directory of the site, so a script that built a new release directory for every
     * deployment becomes one that updates the site where it is.
     *
     * @return array{script: string, notes: list<string>}
     */
    public static function deployment(Site $site, string $forgeScript): array
    {
        $php = 'php'.VitoServices::phpVersion();
        $notes = [];
        $releases = str_contains($forgeScript, '$CREATE_RELEASE()') || str_contains($forgeScript, '$ACTIVATE_RELEASE()');
        $lines = [];

        foreach (preg_split('/\R/', trim($forgeScript)) ?: [] as $line) {
            $trimmed = trim($line);

            if (in_array($trimmed, ['$CREATE_RELEASE()', '$ACTIVATE_RELEASE()'], true) || preg_match('#^cd\s+(\$FORGE_RELEASE_DIRECTORY|\$FORGE_SITE_PATH|(?:~|\$HOME|\$\{HOME\}|/home/[^/\s]+)/'.preg_quote($site->domain, '#').'(/current)?)/?\s*$#', $trimmed) === 1) {
                continue;
            }

            if ($trimmed === '$RESTART_QUEUES()') {
                $lines[] = "{$php} artisan queue:restart || true";
                $lines[] = "{$php} artisan horizon:terminate || true";

                continue;
            }

            if (preg_match('/^git\s+pull\b/', $trimmed) === 1) {
                continue;
            }

            $line = self::translate($site, $line, '$SITE_PATH');

            // The user of a site has no sudo on a Vito server. Reloading PHP-FPM after a deployment is left out.
            if (preg_match('/\bsudo\b/', $line) === 1) {
                $notes[] = 'A line that needs sudo was left out of the deploy script: '.trim($trimmed);
                $line = '# Not carried over, the site user has no sudo: '.trim($line);
            }

            $lines[] = $line;
        }

        if ($releases) {
            $notes[] = 'Forge built a new release directory for every deployment. In Vito the site is updated where it is; switch on modern deployment there if deployments have to stay free of downtime.';
        }

        return ['script' => trim("cd \$SITE_PATH\ngit pull origin \$BRANCH\n".implode("\n", $lines)), 'notes' => $notes];
    }

    /**
     * The deploy script of a Forge site with zero-downtime deployments, for a deployment in releases on Vito: what
     * Forge ran between creating and activating the release builds the new release, what came after runs once it
     * is live.
     *
     * @return array{build: string, after: string, notes: list<string>}
     */
    public static function release(Site $site, string $forgeScript): array
    {
        $php = 'php'.VitoServices::phpVersion();
        $notes = [];
        $build = [];
        $after = [];
        $live = false;

        foreach (preg_split('/\R/', trim($forgeScript)) ?: [] as $line) {
            $trimmed = trim($line);

            if ($trimmed === '$ACTIVATE_RELEASE()') {
                $live = true;

                continue;
            }

            // The release directory is where the script already is; Git is done by the release script itself.
            if ($trimmed === '$CREATE_RELEASE()' || preg_match('/^git\s+pull\b/', $trimmed) === 1
                || preg_match('#^cd\s+(\$FORGE_RELEASE_DIRECTORY|\$FORGE_SITE_PATH|(?:~|\$HOME|\$\{HOME\}|/home/[^/\s]+)/'.preg_quote($site->domain, '#').'(/current)?)/?\s*$#', $trimmed) === 1) {
                continue;
            }

            if ($trimmed === '$RESTART_QUEUES()') {
                $lines = ["{$php} artisan queue:restart || true", "{$php} artisan horizon:terminate || true"];
            } else {
                $translated = self::translate($site, $line, $live ? '"$BASE/current"' : '"$RELEASE"');

                if (preg_match('/\bsudo\b/', $translated) === 1) {
                    $notes[] = 'A line that needs sudo was left out of the deploy script: '.$trimmed;
                    $translated = '# Not carried over, the site user has no sudo: '.trim($translated);
                }

                $lines = [$translated];
            }

            $live ? array_push($after, ...$lines) : array_push($build, ...$lines);
        }

        return ['build' => implode("\n", $build), 'after' => implode("\n", $after), 'notes' => $notes];
    }

    /**
     * The command of a Forge background process as the command of a Vito worker of the site.
     */
    public static function worker(Site $site, string $command, ?string $directory, string $path): string
    {
        $command = self::translate($site, trim($command), $path);
        $inSite = $directory !== null && preg_match('#^/home/[^/]+/'.preg_quote($site->domain, '#').'(/|$)#', $directory) === 1;

        // Forge starts a process in its directory; a Vito worker has none, so a relative artisan gets its path.
        return $inSite ? preg_replace('#^(\S*php\S*\s+)artisan\b#', '$1'.$path.'/artisan', $command) : $command;
    }

    private static function translate(Site $site, string $line, string $path): string
    {
        $php = 'php'.VitoServices::phpVersion();

        // The directory of the site, however the script names it: in full, from the home directory, or with $HOME.
        $line = preg_replace('#(?<![\w/.-])(?:~|\$HOME|\$\{HOME\}|/home/[^/\s]+)/'.preg_quote($site->domain, '#').'(/current)?(?=/|\s|$|["\'])#', $path, $line);

        $line = strtr($line, [
            '$FORGE_RELEASE_DIRECTORY' => $path,
            '$FORGE_SITE_PATH' => $path,
            '$FORGE_SITE_BRANCH' => '$BRANCH',
            '$FORGE_COMPOSER' => 'composer',
            '$FORGE_PHP_FPM' => "{$php}-fpm",
            '$FORGE_PHP' => $php,
        ]);

        return preg_replace('/\bphp\d\.\d\b/', $php, $line);
    }
}
