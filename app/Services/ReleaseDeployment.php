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
     * @return array{commit: string, shared: list<string>, refused: list<string>}|null Null when the site is no checkout of a repository.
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
        echo '---LOCK---'
        cat composer.lock 2>/dev/null || true
        BASH;

        $user = $site->site_user ?: TransferScript::loginUser(Panel::SpinupWp);
        $output = Process::timeout(300)->input($script)->run(app(SiteBackup::class)->sshCommand($server, $user).' bash -s')->throw()->output();

        if (str_contains($output, 'no-repository')) {
            return null;
        }

        if (preg_match('/^commit=([a-f0-9]{40})$/m', $output, $commit) !== 1
            || preg_match('/---OTHER---\n(.*)---TRACKED---\n(.*)---IGNORE---\n(.*)---LOCK---\n(.*)$/s', $output, $parts) !== 1) {
            throw new RuntimeException("The repository of {$site->domain} could not be read on {$server->name}.");
        }

        $lines = fn (string $text): array => array_values(array_filter(array_map('trim', explode("\n", $text)), fn (string $line) => $line !== ''));

        return [
            'commit' => $commit[1],
            'shared' => self::shared($lines($parts[1]), $lines($parts[2]), $lines($parts[3])),
            'refused' => self::refusedBy($parts[4], VitoServices::phpVersion()),
        ];
    }

    /**
     * The same for a Forge site with zero-downtime deployments. Forge keeps what belongs to the installation beside
     * the releases and links it into each of them, so the links of the live release that lead out of it are the
     * shared paths.
     *
     * @return array{commit: string, shared: list<string>, refused: list<string>, forge_release: string}|null Null when the site has
     *                                                                                                        no releases.
     */
    public function inspectForge(Server $server, Site $site): ?array
    {
        $path = TransferScript::sitePath(Panel::Forge, $site);

        $script = <<<BASH
        cd {$path} || exit 3
        [ -L current ] && [ -d releases ] || { echo no-releases; exit 0; }
        RELEASE=\$(readlink -f current)
        echo "release=\$(basename "\$RELEASE")"
        echo "commit=\$(git -C "\$RELEASE" rev-parse HEAD 2>/dev/null)"
        echo '---LINKS---'
        cd "\$RELEASE" && find . -maxdepth 3 -type l -not -path './node_modules/*' -not -path './vendor/*' | while read -r link; do
            # Where the link itself points, not where that ends up: `artisan storage:link` links public/storage to
            # the storage of its own release, which every release makes for itself.
            target=\$(readlink "\$link")
            case "\$target" in {$path}/releases/*) ;; {$path}/*) echo "\${link#./} \$([ -d "\$target" ] && echo dir || echo file) \${target#{$path}/}" ;; esac
        done
        echo '---LOCK---'
        cat composer.lock 2>/dev/null || true
        BASH;

        $output = Process::timeout(300)->input($script)->run(app(SiteBackup::class)->sshCommand($server, $site->site_user ?: TransferScript::loginUser(Panel::Forge)).' bash -s')->throw()->output();

        if (str_contains($output, 'no-releases')) {
            return null;
        }

        if (preg_match('/^release=(\S+)$/m', $output, $release) !== 1 || preg_match('/---LINKS---\n(.*)---LOCK---\n(.*)$/s', $output, $parts) !== 1) {
            throw new RuntimeException("The releases of {$site->domain} could not be read on {$server->name}.");
        }

        preg_match('/^commit=([a-f0-9]{40})$/m', $output, $commit);

        $links = collect(preg_split('/\R/', trim($parts[1])) ?: [])
            ->map(fn (string $line) => explode(' ', trim($line)))
            ->filter(fn (array $link) => in_array(count($link), [2, 3], true) && collect([$link[0], $link[2] ?? $link[0]])->every(fn (string $name) => preg_match('#^[\w.@+/-]+$#', $name) === 1 && ! str_contains($name, '..')));
        // A link can lie elsewhere in the release than what it names beside the releases: public/videos -> videos.
        $sources = $links->filter(fn (array $link) => rtrim($link[2] ?? $link[0], '/') !== $link[0])->mapWithKeys(fn (array $link) => [$link[0] => rtrim($link[2], '/')])->all();
        $shared = $links
            ->map(fn (array $link) => $link[0].($link[1] === 'dir' ? '/' : ''))
            ->sort()->values()->all();

        return ['commit' => $commit[1] ?? '', 'shared' => $shared, 'refused' => self::refusedBy($parts[2], VitoServices::phpVersion()), 'forge_release' => $release[1], 'sources' => $sources];
    }

    /**
     * Shell commands that turn the copy of a Forge site (its directory with the live release and what lies beside
     * the releases) into our layout: the live release becomes the first release, what lay beside the releases the
     * shared directory.
     *
     * @param  list<string>  $shared
     */
    public static function adoptForgeCommands(array $shared, string $path, string $forgeRelease, ?string $oldPath = null, array $sources = []): string
    {
        $base = rtrim($path, '/').'/'.self::DIRECTORY;
        $staged = "{$base}/forge";
        $release = "{$base}/releases/initial";
        $lines = ["mkdir -p {$base}/shared {$base}/releases", "rm -rf {$release}", "mv {$staged}/releases/".escapeshellarg($forgeRelease)." {$release}"];

        foreach ($shared as $item) {
            $name = rtrim($item, '/');
            $from = $sources[$name] ?? $name;
            $lines[] = "if [ -e \"{$staged}/{$from}\" ]; then mkdir -p \"\$(dirname \"{$base}/shared/{$from}\")\" && rm -rf \"{$base}/shared/{$from}\" && mv \"{$staged}/{$from}\" \"{$base}/shared/{$from}\"; fi";
        }

        // An .env that names a file of the installation by its full path, such as an SQLite database in the storage
        // directory, names where that file is now.
        if ($oldPath !== null) {
            $old = preg_quote(rtrim($oldPath, '/'), '#');
            $lines[] = "if [ -f {$base}/shared/.env ]; then sed -i -E -e 's#{$old}/(current|releases/[0-9A-Za-z_.-]+)\\b#{$base}/current#g' -e 's#{$old}/#{$base}/shared/#g' {$base}/shared/.env; fi";
        }

        return implode("\n", [...$lines, self::linkCommands($shared, $release, $base, $sources),
            // What else somebody put beside the releases is kept, out of the way of the site.
            "rm -rf {$staged}/releases {$staged}/current",
            "if [ -n \"\$(ls -A {$staged})\" ]; then rm -rf {$base}/from-old-server && mv {$staged} {$base}/from-old-server && chmod 700 {$base}/from-old-server; else rm -rf {$staged}; fi",
            "ln -sfn {$release} {$base}/current"]);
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
     * The packages of a composer.lock that do not allow the PHP version of the new server. `composer install` stops
     * on them, so no deployment gets through until the repository was updated.
     *
     * @return list<string>
     */
    public static function refusedBy(string $lock, string $php): array
    {
        $packages = json_decode($lock, true)['packages'] ?? [];
        $version = array_map('intval', explode('.', $php.'.0.0'));
        $number = fn (array $parts): int => ($parts[0] ?? 0) * 1_000_000 + ($parts[1] ?? 0) * 1_000 + ($parts[2] ?? 0);
        $running = $number([$version[0], $version[1], 99]);

        $allows = function (string $constraint) use ($number, $running, $version): bool {
            $constraint = trim($constraint);

            if (preg_match('/^(\^|~|>=|<=|>|<|=|!=)?\s*v?(\d+)(?:\.(\d+|\*|x))?(?:\.(\d+|\*|x))?/', $constraint, $found) !== 1) {
                return true;
            }

            [$operator, $major, $minor, $patch] = [$found[1] ?? '', (int) $found[2], $found[3] ?? null, $found[4] ?? null];
            $wildcard = fn (?string $part): bool => $part === null || $part === '*' || $part === 'x';
            $lower = $number([$major, $wildcard($minor) ? 0 : (int) $minor, $wildcard($patch) ? 0 : (int) $patch]);

            return match ($operator) {
                '^' => $running >= $lower && $version[0] === $major,
                // ~8.2 allows every 8.x from 8.2 on; ~8.2.0 only 8.2.x.
                '~' => $running >= $lower && $version[0] === $major && ($wildcard($patch) || $version[1] === (int) $minor),
                '>=' => $running >= $lower,
                '>' => $running > $lower,
                '<' => $number([$version[0], $version[1], 0]) < $lower,
                '<=' => $number([$version[0], $version[1], 0]) <= $lower,
                '!=' => true,
                default => $version[0] === $major && ($wildcard($minor) || $version[1] === (int) $minor),
            };
        };

        $refused = [];

        foreach ($packages as $package) {
            $constraint = $package['require']['php'] ?? null;

            if (! is_string($constraint)) {
                continue;
            }

            // A range written with a hyphen, 8.1 - 8.5, means from the first to the second, both included.
            $constraint = (string) preg_replace_callback('/(\d+(?:\.\d+){0,2})\s+-\s+(\d+)(?:\.(\d+))?(?:\.(\d+))?/', fn (array $range): string => ">={$range[1]} <".(isset($range[4]) ? "={$range[2]}.{$range[3]}.{$range[4]}" : (isset($range[3]) ? "{$range[2]}.".((int) $range[3] + 1) : ((int) $range[2] + 1).'.0')), $constraint);

            // ">= 7" is ">=7": a space after the sign does not start another part.
            $constraint = (string) preg_replace('/(\^|~|>=|<=|!=|>|<|=)\s+(?=v?\d)/', '$1', $constraint);

            // Alternatives are separated by ||, and every part of an alternative has to hold.
            $allowed = collect(preg_split('/\s*\|\|?\s*/', $constraint))->contains(
                fn (string $alternative) => collect(preg_split('/\s*,\s*|\s+(?=[\^~<>=!\d])/', trim($alternative)))->filter()->every($allows)
            );

            if (! $allowed) {
                $refused[] = "{$package['name']} {$package['version']} (php {$constraint})";
            }
        }

        return $refused;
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
    public static function script(string $commands, array $shared, string $after = '', array $sources = []): string
    {
        // Forge's name for the directory beside the releases is the shared directory here. What the script links into
        // the release from there itself is left to it: it may put files of the repository there first.
        $root = str_contains($commands.$after, 'FORGE_SITE_ROOT') ? "\nexport FORGE_SITE_ROOT=\"\$BASE/shared\"" : '';
        $shared = array_values(array_filter($shared, fn (string $item) => ! isset($sources[rtrim($item, '/')]) || ! str_contains($commands, '$FORGE_SITE_ROOT/'.$sources[rtrim($item, '/')])));
        $after = trim(str_replace("\r", '', $after));
        $afterwards = $after === '' ? '' : "\n\n# After the switch, in the release that is live now.\ncd \"\$BASE/current\"\n{$after}";
        $directory = self::DIRECTORY;
        $keep = self::KEEP;
        $commands = trim(str_replace("\r", '', $commands));
        $links = self::linkCommands($shared, '$RELEASE', sources: $sources);

        return <<<BASH
        # Written by the Vito migrator. Every deployment is built in its own directory and goes live by switching
        # one link, so requests are answered by the old release until the new one is complete.
        BASE="\$SITE_PATH/{$directory}"
        RELEASE="\$BASE/releases/\$(date +%Y%m%d%H%M%S)"{$root}

        cd "\$SITE_PATH"
        git fetch origin "\$BRANCH"
        mkdir -p "\$RELEASE" "\$BASE/shared"
        # A release that could not be built is not kept.
        trap 'rm -rf "\$RELEASE"' ERR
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
        ls -1d "\$BASE"/releases/*/ | sort | head -n -{$keep} | xargs -r rm -rf{$afterwards}
        BASH;
    }

    /**
     * Shell commands that put the shared paths of an installation into a release as links.
     *
     * @param  list<string>  $shared
     */
    public static function linkCommands(array $shared, string $release, string $base = '$BASE', array $sources = []): string
    {
        $lines = [];

        foreach ($shared as $path) {
            $name = rtrim($path, '/');
            // Beside the releases it can have another name than in them.
            $kept = $sources[$name] ?? $name;

            // A shared directory always exists; a shared file is only linked where the installation has it.
            $lines[] = str_ends_with($path, '/')
                ? "mkdir -p \"{$base}/shared/{$kept}\" \"\$(dirname \"{$release}/{$name}\")\" && rm -rf \"{$release}/{$name}\" && ln -sfn \"{$base}/shared/{$kept}\" \"{$release}/{$name}\""
                : "if [ -e \"{$base}/shared/{$kept}\" ]; then mkdir -p \"\$(dirname \"{$release}/{$name}\")\" && rm -rf \"{$release}/{$name}\" && ln -sfn \"{$base}/shared/{$kept}\" \"{$release}/{$name}\"; fi";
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
