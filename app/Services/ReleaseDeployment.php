<?php

namespace App\Services;

use App\Enums\Panel;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Sites that are deployed from a repository come to Vito with releases: every deployment is built in a directory of
 * its own and goes live by switching one link, so a push never serves a half-updated application.
 *
 * Inside the directory of the site, which stays the clone Vito made:
 *
 *   .deploy/releases/<time>   one directory per deployment
 *   .deploy/shared            what belongs to this installation and not to the repository: configuration, caches, logs
 *   .deploy/current           link to the release that is live; the web server answers from here
 */
class ReleaseDeployment
{
    public const DIRECTORY = '.deploy';

    /**
     * How many releases stay on the server.
     */
    public const KEEP = 5;

    /**
     * What a deployment builds again and no installation owns.
     */
    private const BUILT = ['vendor', 'node_modules', '.git'];

    /**
     * Files a repository keeps in a directory only so that the directory exists.
     */
    private const PLACEHOLDERS = ['.htaccess', 'index.php', 'index.html', '.gitkeep', '.gitignore', '.keep'];

    /**
     * Read from the running site which commit it is on and which of its files belong to the installation.
     *
     * @return array{commit: string, shared: list<string>}|null Null when the site is no checkout of a repository.
     */
    public function inspect(Server $server, Site $site): ?array
    {
        $home = dirname(TransferScript::sitePath(Panel::SpinupWp, $site));

        // SpinupWP keeps the repository next to the files; a site somebody cloned by hand has it among them.
        $script = <<<BASH
        cd {$home}/files || exit 3
        if [ -d {$home}/git ]; then export GIT_DIR={$home}/git GIT_WORK_TREE={$home}/files; elif [ ! -d .git ]; then echo no-repository; exit 0; fi
        echo "commit=\$(git rev-parse HEAD)"
        echo '---OTHER---'
        git status --porcelain --ignored | grep -E '^(!!|\\?\\?) ' | cut -c4-
        echo '---TRACKED---'
        git ls-files
        echo '---IGNORE---'
        cat .gitignore 2>/dev/null || true
        BASH;

        $user = $site->site_user ?: TransferScript::loginUser(Panel::SpinupWp);
        $output = Process::timeout(300)->input($script)->run(app(SiteBackup::class)->sshCommand($server, $user).' bash -s')->throw()->output();

        if (str_contains($output, 'no-repository')) {
            return null;
        }

        if (preg_match('/^commit=([a-f0-9]{40})$/m', $output, $commit) !== 1
            || preg_match('/---OTHER---\n(.*)---TRACKED---\n(.*)---IGNORE---\n(.*)$/s', $output, $parts) !== 1) {
            throw new RuntimeException("The repository of {$site->domain} could not be read on {$server->name}.");
        }

        $lines = fn (string $text): array => array_values(array_filter(array_map('trim', explode("\n", $text)), fn (string $line) => $line !== ''));

        return ['commit' => $commit[1], 'shared' => self::shared($lines($parts[1]), $lines($parts[2]), $lines($parts[3]))];
    }

    /**
     * Which paths are kept across deployments, from what Git does not track on the running site.
     *
     * A file next to tracked code is shared as a file. A file in a directory that the repository only holds open
     * (caches, logs, uploads) makes the whole directory shared, so that what the application writes there tomorrow
     * is kept as well. Directories end with a slash.
     *
     * @param  list<string>  $other  Ignored and untracked paths as `git status` prints them.
     * @param  list<string>  $tracked
     * @param  list<string>  $ignoreRules  The lines of .gitignore.
     * @return list<string>
     */
    public static function shared(array $other, array $tracked, array $ignoreRules): array
    {
        $holdsCode = function (string $directory) use ($tracked): bool {
            foreach ($tracked as $file) {
                if (str_starts_with($file, $directory.'/') && ! in_array(basename($file), self::PLACEHOLDERS, true)) {
                    return true;
                }
            }

            return false;
        };

        // A rule such as /log/*.log names a directory the application writes to, even where it is still empty.
        foreach ($ignoreRules as $rule) {
            $rule = trim($rule, '/');

            if (! str_starts_with($rule, '#') && ! str_starts_with($rule, '!') && str_contains(basename($rule), '*') && dirname($rule) !== '.' && ! str_contains(dirname($rule), '*')) {
                $other[] = dirname($rule).'/.';
            }
        }

        $shared = [];

        foreach ($other as $path) {
            $isDirectory = str_ends_with($path, '/');
            $path = trim($path, '/');

            if ($path === '' || in_array(explode('/', $path)[0], self::BUILT, true) || str_contains($path, '..') || preg_match('#^[\w.@+/ -]+$#', $path) !== 1) {
                continue;
            }

            $parent = dirname($path);

            $shared[] = match (true) {
                $isDirectory => $path.'/',
                $parent !== '.' && ! $holdsCode($parent) => $parent.'/',
                str_ends_with($path, '/.') => null,
                default => $path,
            };
        }

        $shared = array_values(array_unique(array_filter($shared)));
        sort($shared);

        // What lies inside a shared directory is shared with it.
        return array_values(array_filter($shared, fn (string $path) => collect($shared)->doesntContain(
            fn (string $directory) => $directory !== $path && str_ends_with($directory, '/') && str_starts_with($path, $directory)
        )));
    }

    /**
     * The directory the web server answers from, given the directory of the site in Vito.
     */
    public static function current(string $path): string
    {
        return rtrim($path, '/').'/'.self::DIRECTORY.'/current';
    }

    /**
     * Whether the commands that build a release need Node.js on the server.
     */
    public static function needsNode(string $commands): bool
    {
        return preg_match('/\b(npm|npx|yarn|pnpm|node)\b/', $commands) === 1;
    }

    /**
     * The deployment script for Vito. It runs as the user of the site, in the directory of the site.
     *
     * @param  list<string>  $shared
     */
    public static function script(string $commands, array $shared): string
    {
        $directory = self::DIRECTORY;
        $keep = self::KEEP;
        $commands = trim(str_replace("\r", '', $commands));
        $links = self::linkCommands($shared, '$RELEASE');

        return <<<BASH
        # Written by the Vito migrator. Every deployment is built in its own directory and goes live by switching
        # one link, so requests are answered by the old release until the new one is complete.
        BASE="\$SITE_PATH/{$directory}"
        RELEASE="\$BASE/releases/\$(date +%Y%m%d%H%M%S)"

        cd "\$SITE_PATH"
        git fetch origin "\$BRANCH"
        mkdir -p "\$RELEASE" "\$BASE/shared"
        git archive "origin/\$BRANCH" | tar -x -C "\$RELEASE"

        # What belongs to this installation and not to the repository.
        {$links}

        # Build the release. Nothing is live yet; when a command fails the deployment stops here.
        cd "\$RELEASE"
        {$commands}

        # Go live.
        ln -sfn "\$RELEASE" "\$BASE/current.new"
        mv -Tf "\$BASE/current.new" "\$BASE/current"
        echo "Release \$(basename "\$RELEASE") is live."

        # Keep the last {$keep} releases.
        ls -1d "\$BASE"/releases/*/ | sort | head -n -{$keep} | xargs -r rm -rf
        BASH;
    }

    /**
     * Shell commands that put the shared paths of an installation into a release as links.
     *
     * @param  list<string>  $shared
     */
    public static function linkCommands(array $shared, string $release, string $base = '$BASE'): string
    {
        $lines = [];

        foreach ($shared as $path) {
            $name = rtrim($path, '/');

            // A shared directory always exists; a shared file is only linked where the installation has it.
            $lines[] = str_ends_with($path, '/')
                ? "mkdir -p \"{$base}/shared/{$name}\" \"\$(dirname \"{$release}/{$name}\")\" && rm -rf \"{$release}/{$name}\" && ln -sfn \"{$base}/shared/{$name}\" \"{$release}/{$name}\""
                : "if [ -e \"{$base}/shared/{$name}\" ]; then mkdir -p \"\$(dirname \"{$release}/{$name}\")\" && rm -rf \"{$release}/{$name}\" && ln -sfn \"{$base}/shared/{$name}\" \"{$release}/{$name}\"; fi";
        }

        return $lines === [] ? 'true' : implode("\n", $lines);
    }

    /**
     * Shell commands that turn a copy of the old site into the first release: what belongs to the installation
     * moves to the shared directory and is linked back, and the release goes live.
     *
     * @param  list<string>  $shared
     */
    public static function adoptCommands(array $shared, string $path): string
    {
        $base = rtrim($path, '/').'/'.self::DIRECTORY;
        $release = "{$base}/releases/initial";
        $lines = ["mkdir -p {$base}/shared"];

        foreach ($shared as $item) {
            $name = rtrim($item, '/');
            $lines[] = "if [ -e \"{$release}/{$name}\" ] && [ ! -L \"{$release}/{$name}\" ]; then mkdir -p \"\$(dirname \"{$base}/shared/{$name}\")\" && rm -rf \"{$base}/shared/{$name}\" && mv \"{$release}/{$name}\" \"{$base}/shared/{$name}\"; fi";
        }

        return implode("\n", [...$lines, self::linkCommands($shared, $release, $base), "ln -sfn {$release} {$base}/current"]);
    }
}
