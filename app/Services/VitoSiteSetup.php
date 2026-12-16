<?php

namespace App\Services;

use App\Enums\Panel;
use App\Enums\Provider;
use App\Exceptions\StepBlocked;
use App\Models\DnsRecord;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Gives a site that comes from SpinupWP on a Vito server what SpinupWP gave it and Vito does not: the Nginx page
 * cache with its exclusions, the hardening rules, password protection, redirects from its additional domains,
 * Brotli and gzip compression, the PHP settings and extensions it ran with, a certificate, and its cron entries.
 * SpinupWP serves every site with the same kind of vhost, WordPress or not, and so does this.
 *
 * Vito would overwrite such a vhost, so its vhost generation has to be switched off for the site first.
 * Everything is written again on every run, so the step can be repeated.
 */
class VitoSiteSetup
{
    /** Where the certificates that sites bring along from SpinupWP wait on the server for their replacement. */
    private const string CARRIED_OVER = '/etc/ssl/vito-migrator';

    /** The PHP settings that are read from the running site and set again on the new server. */
    private const array INI = [
        'memory_limit', 'max_execution_time', 'max_input_time', 'max_input_vars', 'upload_max_filesize', 'post_max_size',
        'opcache.memory_consumption', 'opcache.max_accelerated_files', 'opcache.interned_strings_buffer',
        'opcache.validate_timestamps', 'opcache.revalidate_freq',
    ];

    /**
     * @param  array{ini: array<string, string>, pm: string, children: int, modules: list<string>, crontab: string}|null  $probe  What was
     *                                                                                                                            recorded while the site ran on SpinupWP; read from the source server when missing.
     * @param  bool  $inPlace  The server was rebuilt where it stood: DNS points at it already and there is no other copy of the site.
     * @param  list<array{directory: string, paths: array<string, string>, socket: string, user: string}>  $neighbours  The other sites of the old server that are on the target already: a vhost may answer from their directories.
     * @return list<string> What was done, one line each.
     */
    public function configure(Site $site, Server $source, Server $target, ?string $path = null, ?array $probe = null, bool $inPlace = false, array $neighbours = []): array
    {
        $user = $site->systemUser();
        $path = TransferScript::sitePath(Panel::Vito, $site, $path);
        $root = TransferScript::webRoot(Panel::Vito, $site, $path);
        $probe ??= $this->probe($site, $source);
        $cache = SetupItem::query()->where('site_id', $site->id)->where('key', 'page_cache')->value('data');
        $rules = SetupItem::query()->where('site_id', $site->id)->where('key', 'nginx_rules')->value('data') ?? [];
        $php = VitoServices::phpVersion();
        $protected = SetupItem::query()->where('site_id', $site->id)->where('key', 'basic_auth')->exists();

        // Without its password file a protected site would be public, so it is not set up at all.
        $passwords = $protected
            ? (ConfigBackup::htpasswd($source, $site) ?? throw new StepBlocked("{$site->domain} is password protected, and its password file is not in the configuration backup of {$source->name}. Take that backup (again) with the step \"Back up the server configuration\" of {$source->name}; it needs sudo there."))
            : null;

        $this->root($target, $this->baseScript($site, $user, $path, $php, $probe, $cache));

        if ($passwords !== null) {
            $this->root($target, "install -d -m 755 /etc/nginx/htpasswd\ncat > /etc/nginx/htpasswd/{$site->domain} <<'HTPASSWD'\n{$passwords}\nHTPASSWD\nchmod 644 /etc/nginx/htpasswd/{$site->domain}");
        }

        $lines = [
            'PHP '.$php.': '.collect($probe['ini'])->map(fn ($value, $key) => "{$key}={$value}")->implode(', ').", pm={$probe['pm']} with up to ".max(5, (int) $probe['children'], (int) ($probe['pool']['pm.max_children'] ?? 0)).' processes.',
            $cache ? "Page cache: {$cache['duration']}{$cache['duration_unit']} with the path, cookie and query parameter rules of SpinupWP; ".($site->is_wordpress ? 'purged through the SpinupWP plugin.' : 'it expires by itself, the site has no plugin that purges it.') : 'No page cache, as on SpinupWP.',
            'Brotli and gzip compression for text responses.',
        ];

        $certificates = "/etc/letsencrypt/live/{$site->domain}";

        if ($inPlace) {
            [$certificates, $lines[]] = $this->certificateInPlace($site, $source, $target, $root);
        } else {
            $lines[] = $this->ensureCertificate($site, $target);
        }

        $covered = $this->certificateNames($site, $target);

        if ($elsewhere = array_values(array_filter(array_diff($site->hostnames(), $covered), fn (string $host) => ! in_array('*.'.Str::after($host, '.'), $covered, true)))) {
            $lines[] = '! '.implode(', ', $elsewhere).' '.(count($elsewhere) === 1 ? 'leads' : 'lead').' to another server of the inventory, so the certificate does not cover '.(count($elsewhere) === 1 ? 'it' : 'them').'. The site still answers under '.(count($elsewhere) === 1 ? 'that name' : 'those names').' here.';
        }

        // On Vito the web server is a user of its own and reads the files of a site through the group of the site
        // user. Where the web server ran as the owner of the files, as on Forge, it could serve whatever the
        // application wrote, also what the application made for its owner only.
        if (! $site->is_wordpress) {
            $lines[] = $this->keepReadable($site, $target, $root);
        }

        $lines[] = self::unreadableLine($this->unreadable($target, $root));
        $lines = [...$lines, ...$this->bridge($site, $target, $user, $path, $neighbours)];

        // A PHP site whose vhost holds rules somebody wrote keeps them.
        if ($probe['custom_vhost'] ?? false) {
            $old = TransferScript::sitePath($source->panel === Panel::Vito ? Panel::Forge : $source->panel, $site);
            $base = (string) preg_replace('#/'.preg_quote(ReleaseDeployment::DIRECTORY, '#').'/current$#', '', $path);
            $released = $base !== $path;
            $paths = $released ? ["{$old}/current" => $path, "{$old}/releases" => $base.'/'.ReleaseDeployment::DIRECTORY.'/releases', "{$old}/" => $base.'/'.ReleaseDeployment::DIRECTORY.'/shared/'] : ["{$old}/" => "{$path}/"];
            // What the vhost names in the directories of other sites of the server is named where those are now.
            $paths = [...$paths, ...array_merge(...array_column($neighbours, 'paths'))];
            $custom = ConfigBackup::custom($source, $site, "/run/php/php{$php}-fpm-{$user}.sock", $paths, $probe['omit'] ?? [], array_column($neighbours, 'socket', 'directory'))
                ?? throw new StepBlocked("{$site->domain} has a vhost with rules of its own, and that vhost is not in the configuration backup of {$source->name}.");

            $everything = $custom['body']."\n".implode("\n", array_column($custom['extra'], 'body'));

            if (preg_match('#'.preg_quote(dirname($old), '#').'/[^\s;]+#', $everything, $elsewhere) === 1) {
                throw new StepBlocked("The vhost of {$site->domain} answers from {$elsewhere[0]}, the directory of another site of {$source->name}. Set that site up on {$target->name} first, then run this step again.");
            }

            foreach ($custom['sockets'] as $socket => $directory) {
                $lines[] = $this->carryPool($source, $target, $socket, $directory, $paths, $neighbours, $user, $php);
            }

            // Zones the vhost names whose caches lie in the directory of the site: defined where the site is now.
            $zones = collect($probe['zones'] ?? [])->map(fn (array $zone) => str_replace(array_keys($paths), array_values($paths), $zone['line'].' '))
                ->filter(fn (string $line) => preg_match('/keys_zone=([A-Za-z0-9_]+):/', $line, $zone) === 1 && preg_match('/\b'.preg_quote($zone[1], '/').'\b/', $custom['body']) === 1)
                ->map(fn (string $line) => trim($line))->values();

            if ($zones->isNotEmpty()) {
                $directories = $zones->map(fn (string $line) => preg_match('#^\S+ (/\S+) #', $line, $found) === 1 ? escapeshellarg($found[1]) : null)->filter()->implode(' ');

                $this->root($target, "WEB=\$(awk '\$1 == \"user\" {gsub(\";\", \"\", \$2); print \$2; exit}' /etc/nginx/nginx.conf); WEB=\${WEB:-www-data}\n"
                    ."for dir in {$directories}; do mkdir -p \"\$dir\" && chown -R \"\$WEB\":\"\$WEB\" \"\$dir\" && chmod 750 \"\$dir\"; done\n"
                    ."cat > /etc/nginx/conf.d/zones-{$site->domain}.conf <<'ZONES'\n# Written by the Vito migrator: cache zones of {$site->domain}.\n".$zones->implode("\n")."\nZONES");
                $lines[] = 'Web server: '.$zones->count().' cache '.($zones->count() === 1 ? 'zone' : 'zones').' of the site '.($zones->count() === 1 ? 'is' : 'are').' defined again, with the cache in the directory of the site where it is now.';
            }

            $this->root($target, "cat > /etc/nginx/sites-available/{$site->domain} <<'VHOST'\n".$this->proxyVhost($site, $root, $custom, $certificates)."\nVHOST\nnginx -t && systemctl reload nginx");
            $lines[] = $this->shareCertificate($site, $target, $user, $root);
            $lines[] = 'Nginx vhost written: HTTPS, redirect from HTTP, and the rules the old vhost held, with PHP at the pool of the site.'
                .($custom['omitted'] ? ' Left out as no longer needed: '.implode(', ', $custom['omitted']).'.' : '')
                .($this->wildcard($site) ? " It answers for every name below {$site->domain}, as before." : '')
                .($custom['extra'] ? ' Beside it, as the old file held them, servers of their own for '.collect($custom['extra'])->map(fn (array $block) => implode(' ', $block['names']))->implode(', ').'.' : '');

            if ($this->wildcard($site)) {
                $lines[] = $this->wildcardLine($site, $target, $certificates);

                return $lines;
            }

            if (str_starts_with($certificates, self::CARRIED_OVER)) {
                $lines[] = $this->replaceCarriedOverCertificate($site, $target, $root)
                    ?? '! A new certificate could not be issued yet. The site keeps running on the one it had; the last step asks for it again.';
            }

            return $lines;
        }

        // A site whose vhost passed requests on to an application keeps doing so, with the rules it had for that.
        if (filled($probe['proxy'] ?? null)) {
            $proxied = ConfigBackup::proxied($source, $site)
                ?? throw new StepBlocked("{$site->domain} passes requests on to {$probe['proxy']}, and the rules of its old vhost are not in the configuration backup of {$source->name}.");

            $this->root($target, "cat > /etc/nginx/sites-available/{$site->domain} <<'VHOST'\n".$this->proxyVhost($site, $root, $proxied, $certificates)."\nVHOST\nnginx -t && systemctl reload nginx");
            $lines[] = "Nginx vhost written: HTTPS, redirect from HTTP, and requests are passed on to {$probe['proxy']} with the rules of the old vhost"
                .($proxied['served'] ? '; '.implode(', ', $proxied['served']).' '.(count($proxied['served']) === 1 ? 'answers' : 'answer').' with the same application, as before' : '').'.';

            if (str_starts_with($certificates, self::CARRIED_OVER)) {
                $lines[] = $this->replaceCarriedOverCertificate($site, $target, $root)
                    ?? '! A new certificate could not be issued yet. The site keeps running on the one it had; the last step asks for it again.';
            }

            return $lines;
        }

        $this->root($target, "cat > /etc/nginx/sites-available/{$site->domain} <<'VHOST'\n".$this->vhost($site, $user, $root, $php, $cache, $rules, $probe, $certificates, $protected, $routing = ConfigBackup::routing($source, $site))."\nVHOST\nnginx -t && systemctl reload nginx");
        $lines[] = 'Nginx vhost written: HTTPS, redirects from HTTP and from the additional domains'
            .(($rules['xmlrpc_protected'] ?? false) ? ', XML-RPC blocked' : '')
            .(($rules['uploads_directory_protected'] ?? false) ? ', no PHP in the uploads directory' : '')
            .($protected ? ', password protection with the users it had' : '').'.';

        if ($closed = array_values(array_diff($routing['deny'] ?? [], [self::DENIED]))) {
            $lines[] = 'Closed, as the vhost on SpinupWP did beyond its defaults: '.implode(', ', $closed).'.';
        }

        if (($routing['try_files'] ?? null) !== null && $routing['try_files'] !== '$uri $uri/ /index.php?$args') {
            $lines[] = "Requests are answered as the vhost on SpinupWP did: try_files {$routing['try_files']}".($routing['error_page'] ? ", error_page {$routing['error_page']}" : '').'.';
        }

        // The site is up with the certificate it had on SpinupWP. Its replacement is asked for now that the vhost
        // answers the challenge; if that does not work yet, the last step asks again.
        if (str_starts_with($certificates, self::CARRIED_OVER)) {
            $lines[] = $this->replaceCarriedOverCertificate($site, $target, $root)
                ?? '! A new certificate could not be issued yet. The site keeps running on the one from its old server; the last step asks for it again.';
        }

        if ($probe['crontab'] !== '' && $inPlace) {
            $lines[] = 'Cron entries of the site user are prepared in /root/'.$user.'.crontab and installed with the last step, after the site was looked at.';
        } elseif ($probe['crontab'] !== '') {
            $lines[] = 'Cron entries of the site user are prepared in /root/'.$user.'.crontab and installed after DNS was switched, so nothing runs twice.';
        }

        return $lines;
    }

    /**
     * What has to happen once DNS points at the new server: cron entries start, and the certificate is issued
     * again over HTTP so that it renews by itself.
     *
     * @return list<string>
     */
    public function finish(Site $site, Server $target, ?string $path = null, bool $inPlace = false): array
    {
        if ($this->wildcard($site)) {
            $user = $site->systemUser();
            $this->root($target, "[ -f /root/{$user}.crontab ] && crontab -u {$user} /root/{$user}.crontab; true");

            return ['Cron entries of the site user are installed.', $this->wildcardLine($site, $target, trim($this->root($target, '[ -d '.self::CARRIED_OVER."/{$site->domain} ] && echo ".self::CARRIED_OVER."/{$site->domain} || echo /etc/letsencrypt/live/{$site->domain}")))];
        }

        if ($inPlace) {
            $user = $site->systemUser();

            if (trim($this->root($target, '[ -d '.self::CARRIED_OVER."/{$site->domain} ] && echo carried || echo own")) === 'carried'
                && $this->replaceCarriedOverCertificate($site, $target, TransferScript::webRoot(Panel::Vito, $site, $path)) === null) {
                throw new RuntimeException("Let's Encrypt still issues no certificate for ".implode(', ', $this->certificateNames($site, $target)).'. The site runs on the certificate it had on its old server, which does not renew. '
                    .Str::limit($this->root($target, "tail -n 6 /root/certbot-{$site->domain}.log 2>/dev/null || true"), 400));
            }

            // The certificate renews by itself; only the cron entries were held back.
            $this->root($target, <<<BASH
            [ -f /root/{$user}.crontab ] && crontab -u {$user} /root/{$user}.crontab
            mkdir -p /etc/letsencrypt/renewal-hooks/deploy
            printf '#!/bin/sh\\nsystemctl reload nginx\\n' > /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh && chmod +x /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
            BASH);

            return ['Cron entries of the site user are installed.', 'The certificate renews by itself over HTTP.'];
        }

        $user = $site->systemUser();
        $path = TransferScript::webRoot(Panel::Vito, $site, $path);
        $domains = implode(' ', array_map(fn (string $host) => "-d {$host}", $this->certificateNames($site, $target)));

        $this->root($target, <<<BASH
        [ -f /root/{$user}.crontab ] && crontab -u {$user} /root/{$user}.crontab
        mkdir -p /etc/letsencrypt/renewal-hooks/deploy
        printf '#!/bin/sh\\nsystemctl reload nginx\\n' > /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh && chmod +x /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
        certbot certonly --webroot -w {$path} {$domains} --cert-name {$site->domain} --force-renewal --non-interactive --agree-tos --register-unsafely-without-email
        systemctl reload nginx
        BASH);

        return ['Cron entries of the site user are installed.', 'The certificate was issued again over HTTP and renews by itself from now on.'];
    }

    /**
     * Read the PHP settings in effect, the PHP extensions and the crontab of the site on its SpinupWP server.
     *
     * @return array{ini: array<string, string>, pm: string, children: int, modules: list<string>, crontab: string}
     */
    public function probe(Site $site, Server $source, ?string $webRoot = null, ?string $user = null): array
    {
        $webRoot ??= TransferScript::webRoot(Panel::SpinupWp, $site);
        $user ??= $site->site_user ?: TransferScript::loginUser(Panel::SpinupWp);
        $file = 'probe-'.Str::lower(Str::random(16)).'.php';
        $keys = var_export(self::INI, true);
        $php = '<?php header("Content-Type: application/json"); $s = function_exists("fpm_get_status") ? fpm_get_status() : []; $pool = []; foreach (glob("/etc/php/".PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION."/fpm/pool.d/*.conf") ?: [] as $f) { $c = @parse_ini_file($f, true, INI_SCANNER_RAW) ?: []; foreach (["pm.max_children", "pm.start_servers", "pm.min_spare_servers", "pm.max_spare_servers", "request_terminate_timeout"] as $k) { if (isset($c[$s["pool"] ?? "www"][$k])) { $pool[$k] = (int) $c[$s["pool"] ?? "www"][$k]; } } } echo json_encode(["ini" => array_map("ini_get", array_combine('.$keys.', '.$keys.')), "pool" => $pool, "pm" => $s["process-manager"] ?? "dynamic", "children" => $s["total-processes"] ?? 5, "modules" => array_map("strtolower", get_loaded_extensions())]);';

        // A site behind a password, or one whose front controller swallows the request, does not answer the probe.
        // Then the settings are read from the configuration of PHP-FPM and of the pool of the site instead.
        $version = preg_match('/^\d+\.\d+$/', (string) $site->php_version) === 1 ? $site->php_version : '';
        $fallback = '$k = '.$keys.'; $ini = array_map("ini_get", array_combine($k, $k)); $file = (string) getenv("POOL"); $pool = $file !== "" ? (string) @file_get_contents($file) : "";'
            // The command line runs without time limits whatever php.ini says, so these two come from the file itself.
            .' $fromFile = @parse_ini_file((string) getenv("FPM_INI"), false, INI_SCANNER_RAW) ?: []; foreach (["max_execution_time", "max_input_time"] as $key) { if (isset($fromFile[$key])) { $ini[$key] = $fromFile[$key]; } }'
            .' foreach ($k as $key) { if (preg_match("/^php_(?:admin_)?value\\[".preg_quote($key, "/")."\\]\\s*=\\s*(.+)$/m", $pool, $m)) { $ini[$key] = trim($m[1]); } }'
            .' preg_match("/^pm\\s*=\\s*(\\w+)/m", $pool, $pm); preg_match("/^pm\\.max_children\\s*=\\s*(\\d+)/m", $pool, $children);'
            .' echo json_encode(["ini" => $ini, "pm" => $pm[1] ?? "dynamic", "children" => (int) ($children[1] ?? 5), "modules" => array_map("strtolower", get_loaded_extensions()), "source" => "configuration"]);';

        $script = "cd {$webRoot} || exit 1\ncat > {$file} <<'PROBE'\n{$php}\nPROBE\n"
            ."OUT=\$(curl -sk --resolve {$site->domain}:443:127.0.0.1 https://{$site->domain}/{$file}); rm -f {$file}\n"
            ."case \"\$OUT\" in\n  '{\"ini\"'*) echo \"\$OUT\" ;;\n  *)\n"
            ."    V={$version}; [ -n \"\$V\" ] || V=\$(php -r 'echo PHP_MAJOR_VERSION.\".\".PHP_MINOR_VERSION;')\n"
            ."    export POOL=\$(grep -lE \"^user *= *\$(whoami)\$\" /etc/php/\$V/fpm/pool.d/*.conf 2>/dev/null | head -n 1)\n"
            ."    export FPM_INI=/etc/php/\$V/fpm/php.ini\n"
            ."    php\$V -c \$FPM_INI <<'FALLBACK'\n<?php {$fallback}\nFALLBACK\n    ;;\nesac\n"
            ."echo; echo '---CRONTAB---'; crontab -l 2>/dev/null | grep -v '^#' || true\n";

        $output = $this->ssh($source, $user, 'bash -s', $script);
        [$json, $crontab] = array_pad(explode('---CRONTAB---', $output, 2), 2, '');
        $data = json_decode(trim($json), true);

        if (! is_array($data) || ! isset($data['ini'])) {
            throw new RuntimeException("The PHP settings of {$site->domain} could not be read on {$source->name}.");
        }

        return [...$data, 'crontab' => trim($crontab)];
    }

    /**
     * Everything on the target that does not need the certificate.
     *
     * @param  array{ini: array<string, string>, pm: string, children: int, modules: list<string>, crontab: string}  $probe
     * @param  array<string, mixed>|null  $cache
     */
    private function baseScript(Site $site, string $user, string $path, string $php, array $probe, ?array $cache): string
    {
        // What PHP allows a request belongs to the pool of the site. A file in conf.d is read by every pool of the
        // server, and the last file wins: the settings of one site would be those of all. Only what the PHP
        // master process holds once for everybody, the opcode cache, is said there.
        $settings = collect($probe['ini'])->filter(fn ($value) => $value !== false && $value !== '');
        $ini = $settings->filter(fn ($value, $key) => str_starts_with((string) $key, 'opcache.'))->map(fn ($value, $key) => "{$key} = {$value}")->implode("\n");
        $ofPool = $settings->reject(fn ($value, $key) => str_starts_with((string) $key, 'opcache.') || preg_match('/^[a-z0-9_.]+$/', (string) $key) !== 1);
        $poolKeys = $ofPool->keys()->map(fn ($key) => preg_quote((string) $key, '/'))->implode('|') ?: 'none';
        $poolValues = $ofPool->map(fn ($value, $key) => "php_value[{$key}] = {$value}")->implode("\n");
        $memory = (string) ($ofPool['memory_limit'] ?? '');
        $pm = $probe['pm'] === 'static' ? 'static' : 'dynamic';
        // As many processes as the pool of the site was allowed, not as many as happened to run when it was asked:
        // a pool that is full answers "bad gateway". On Forge all sites shared one pool; each gets its size.
        $sizes = $probe['pool'] ?? [];
        $children = max(5, (int) $probe['children'], (int) ($sizes['pm.max_children'] ?? 0));
        $spare = isset($sizes['pm.start_servers'], $sizes['pm.min_spare_servers'], $sizes['pm.max_spare_servers']) && $sizes['pm.max_spare_servers'] <= $children && $sizes['pm.min_spare_servers'] <= $sizes['pm.start_servers'] && $sizes['pm.start_servers'] <= $sizes['pm.max_spare_servers']
            ? "; s/^pm.start_servers = .*/pm.start_servers = {$sizes['pm.start_servers']}/; s/^pm.min_spare_servers = .*/pm.min_spare_servers = {$sizes['pm.min_spare_servers']}/; s/^pm.max_spare_servers = .*/pm.max_spare_servers = {$sizes['pm.max_spare_servers']}/"
            : '';
        $terminate = (int) ($sizes['request_terminate_timeout'] ?? 0);
        $modules = implode(' ', array_map(fn (string $module) => "php{$php}-".str_replace('_', '-', $module), array_filter($probe['modules'], fn (string $module) => preg_match('/^[a-z0-9_]+$/', $module) === 1)));
        $oldPath = "/sites/{$site->domain}/files";
        $root = TransferScript::webRoot(Panel::Vito, $site, $path);
        $crontab = str_replace([$oldPath.'/', $oldPath, "/sites/{$site->domain}"], [$path.'/', $path, "/home/{$user}"], $probe['crontab']);
        // SpinupWP gives every site user its own `php` and starts cron in the directory above the files.
        $crontab = str_replace(['~/.local/bin/php ', ' ./files/', ' files/'], ["/usr/bin/php{$php} ", " {$path}/", " {$path}/"], $crontab);
        $crontab = preg_replace('#\bphp8\.\d\b#', "php{$php}", $crontab);

        // The same for what cron runs of WordPress.
        if (trim((string) $crontab) !== '' && $site->is_wordpress && ! str_contains((string) $crontab, 'SPINUPWP_LOG_PATH')) {
            $crontab = "SPINUPWP_LOG_PATH=/home/{$user}/.logs/debug.log\n".$crontab;
        }
        $cacheConf = $cache ? $this->cacheConf($user, $cache) : '';
        $purge = $this->purgeScript($user);

        return <<<BASH
        set -e
        export DEBIAN_FRONTEND=noninteractive
        apt-get install -y -q libnginx-mod-http-brotli-filter libnginx-mod-http-brotli-static >/dev/null 2>&1 || true
        for package in {$modules}; do dpkg -s \$package >/dev/null 2>&1 || apt-get install -y -q \$package >/dev/null 2>&1 || true; done
        # ImageMagick reads SVG, WMF, EXR and more only with the codecs the distribution keeps in a package of their
        # own, and HEIC only with a decoder. A panel installs them with the extension; here they are asked for.
        case " {$modules} " in *-imagick\ *)
            for package in \$(apt-cache search --names-only '^libmagickcore-[0-9.]+q16-[0-9]+-extra\$' 2>/dev/null | awk '{print \$1}' | sort | tail -n 1) libheif-plugin-libde265; do
                dpkg -s \$package >/dev/null 2>&1 || apt-get install -y -q \$package >/dev/null 2>&1 || true
            done;;
        esac
        command -v wp >/dev/null || { curl -fsSL -o /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar && chmod +x /usr/local/bin/wp; }

        cat > /etc/php/{$php}/mods-available/{$user}.ini <<'INI'
        ; The opcode cache as {$site->domain} had it on its old server. Held once by PHP for every site of this server.
        {$ini}
        INI
        ln -sf /etc/php/{$php}/mods-available/{$user}.ini /etc/php/{$php}/fpm/conf.d/99-{$user}.ini

        POOL=/etc/php/{$php}/fpm/pool.d/{$user}.conf
        sed -i -E 's/^pm = .*/pm = {$pm}/; s/^pm.max_children = .*/pm.max_children = {$children}/{$spare}' \$POOL
        if [ {$terminate} -gt 0 ]; then sed -i -E '/^request_terminate_timeout/d' \$POOL; echo 'request_terminate_timeout = {$terminate}' >> \$POOL; fi
        # The settings of the site, in its pool. Memory somebody raised for the site since is not taken back.
        megabytes() { case "\$1" in *G|*g) echo \$(( \${1%[Gg]} * 1024 ));; *M|*m) echo \${1%[Mm]};; -1) echo 999999;; *) echo 0;; esac; }
        HAS=\$(grep -m1 -E '^php_(admin_)?value\[memory_limit\]' \$POOL | cut -d= -f2 | tr -d ' ')
        sed -i -E '/^php_(admin_)?value\[({$poolKeys})\]/d' \$POOL
        cat >> \$POOL <<'POOLVALUES'
        {$poolValues}
        POOLVALUES
        if [ -n "\$HAS" ] && [ -n "{$memory}" ] && [ "\$(megabytes "\$HAS")" -gt "\$(megabytes "{$memory}")" ]; then
            sed -i -E "s/^php_value\\[memory_limit\\] = .*/php_value[memory_limit] = \$HAS/" \$POOL
        fi
        # No open_basedir, as on SpinupWP: WordPress plugins resolve paths outside the home directory.
        sed -i '/^php_admin_value\\[open_basedir\\]/d' \$POOL
        # SpinupWP's own plugin sends WordPress' debug log where this names, out of reach of the web. Without it
        # the log lands in wp-content/debug.log.
        grep -q '^env\\[SPINUPWP_LOG_PATH\\]' \$POOL || echo 'env[SPINUPWP_LOG_PATH] = /home/{$user}/.logs/debug.log' >> \$POOL
        php-fpm{$php} -t && systemctl restart php{$php}-fpm

        cat > /etc/nginx/conf.d/compression.conf <<'NGX'
        # Compress text responses with Brotli, and gzip for clients without it. The stock configuration only compresses HTML.
        gzip_vary on;
        gzip_proxied any;
        gzip_comp_level 5;
        gzip_min_length 256;
        gzip_types text/plain text/css text/xml text/javascript application/javascript application/json application/xml application/rss+xml application/atom+xml application/ld+json application/manifest+json image/svg+xml font/ttf font/otf application/vnd.ms-fontobject;
        brotli on;
        brotli_comp_level 5;
        brotli_min_length 256;
        brotli_types text/plain text/css text/xml text/javascript application/javascript application/json application/xml application/rss+xml application/atom+xml application/ld+json application/manifest+json image/svg+xml font/ttf font/otf application/vnd.ms-fontobject;
        NGX

        install -d -o vito -g {$user} -m 750 /home/{$user}/cache
        install -d -o {$user} -g {$user} -m 700 /home/{$user}/cache-purge /home/{$user}/vito-mu
        cat > /etc/nginx/conf.d/cache-{$user}.conf <<'NGX'
        {$cacheConf}
        NGX
        {$purge}
        {$this->logRotation($user)}

        cat > /root/{$user}.crontab <<'CRON'
        {$crontab}
        CRON
        [ -s /root/{$user}.crontab ] || rm -f /root/{$user}.crontab

        if [ -f {$root}/wp-config.php ] && ! grep -q SPINUPWP_CACHE_PATH {$root}/wp-config.php; then
            sed -i "0,/^define( *'WP_CACHE'/s||define( 'SPINUPWP_CACHE_PATH', '/home/{$user}/cache' );\\n&|" {$root}/wp-config.php
        fi
        [ -d {$root}/wp-content ] && install -d -o {$user} -g {$user} {$root}/wp-content/mu-plugins && install -o {$user} -g {$user} -m 644 /home/{$user}/vito-mu/vito-page-cache-purge.php {$root}/wp-content/mu-plugins/
        {$this->rewritePaths($user, $root, $oldPath, $path)}
        true
        BASH;
    }

    /**
     * Plugins store absolute paths in the database (template folders, upload paths, directory sizes). On the new
     * server those still name the directory of the old one, which no longer exists. Does nothing before the
     * database is there, and nothing a second time.
     */
    private function rewritePaths(string $user, string $root, string $oldPath, string $path): string
    {
        if ($oldPath === $path) {
            return '';
        }

        return <<<BASH
        if [ -f {$root}/wp-config.php ] && (cd / && sudo -u {$user} -H wp --path={$root} db prefix >/dev/null 2>&1); then
            (cd / && sudo -u {$user} -H wp --path={$root} search-replace '{$oldPath}' '{$path}' --all-tables-with-prefix --precise --report-changed-only --format=count 2>&1 | grep -v Deprecated | sed 's/^/paths in the database: /') || true
            # A cache of directory sizes keyed by the old paths; WordPress builds it again.
            (cd / && sudo -u {$user} -H wp --path={$root} transient delete dirsize_cache >/dev/null 2>&1) || true
            (cd / && sudo -u {$user} -H wp --path={$root} cache flush >/dev/null 2>&1) || true
        fi
        BASH;
    }

    /**
     * @param  array<string, mixed>  $cache  The page cache settings as SpinupWP reports them.
     */
    private function cacheConf(string $user, array $cache): string
    {
        $regex = fn (?string $value) => str_replace(['"', ';', "\n"], '', (string) $value);
        $paths = $regex($cache['path_exclusions'] ?? '') ?: '^$';
        $cookies = $regex($cache['cookie_exclusions'] ?? '') ?: '^$';
        $ignored = $regex($cache['ignored_query_params'] ?? '');
        $inactive = ($cache['duration'] ?? 1).($cache['duration_unit'] ?? 'h');

        $conf = <<<NGX
        # Page cache as it was configured on SpinupWP.
        fastcgi_cache_path /home/{$user}/cache levels=1:2 keys_zone={$user}:100m max_size=2g inactive={$inactive} use_temp_path=off;
        map \$request_uri \${$user}_skip_uri { default 0; "~*({$paths})" 1; }
        map \$http_cookie \${$user}_skip_cookie { default 0; "~*({$cookies})" 1; }
        map \$request_method \${$user}_skip_method { default 1; GET 0; HEAD 0; }
        map "\${$user}_skip_uri\${$user}_skip_cookie\${$user}_skip_method" \${$user}_skip_cache { default 1; 000 0; }

        # Query parameters that do not change the page are left out of the cache key. Nginx cannot remove all
        # matches at once: each map removes one such parameter, up to ten per request.

        NGX;

        $previous = '$args';

        for ($i = 1; $i <= 10; $i++) {
            $conf .= $ignored === ''
                ? "map {$previous} \${$user}_args_{$i} { default {$previous}; }\n"
                : "map {$previous} \${$user}_args_{$i} { default {$previous}; \"~*^(?<{$user}a{$i}>.*?)(?:^|&)(?:{$ignored})(?:=[^&]*)?(?=&|\$)(?<{$user}b{$i}>.*)\$\" \"\${$user}a{$i}\${$user}b{$i}\"; }\n";
            $previous = "\${$user}_args_{$i}";
        }

        return $conf
            ."map {$previous} \${$user}_args_clean { default {$previous}; \"~^&+(?<{$user}c>.*)\$\" \${$user}c; }\n"
            ."map \$request_uri \${$user}_path { default \$request_uri; \"~^(?<{$user}p>[^?]*)\" \${$user}p; }\n"
            ."map \${$user}_args_clean \${$user}_cache_uri { default \"\${$user}_path?\${$user}_args_clean\"; \"\" \${$user}_path; }";
    }

    /**
     * Logs hold addresses of visitors, so none stays for longer than two weeks: the logs PHP writes into the home of
     * the site are rotated too, and the ones of Nginx also when nothing was written, as otherwise the old ones of a
     * quiet site would never go.
     */
    private function logRotation(string $user): string
    {
        return <<<BASH
        printf '/home/{$user}/.logs/*.log {\n\tsu {$user} {$user}\n\tdaily\n\trotate 14\n\tifempty\n\tmissingok\n\tcompress\n\tcreate 0640 {$user} {$user}\n}\n' > /etc/logrotate.d/site-{$user}
        [ -f /etc/logrotate.d/nginx ] && sed -i 's/^\([[:space:]]*\)notifempty/\\1ifempty/' /etc/logrotate.d/nginx
        # Those two were written by a package; an upgrade keeps them as they are here and asks nobody.
        printf 'Dpkg::Options { "--force-confdef"; "--force-confold"; };\n' > /etc/apt/apt.conf.d/90-keep-configuration
        BASH;
    }

    /**
     * PHP runs as the site user and cannot delete cache files, which belong to Nginx. The SpinupWP plugin's purge
     * requests are queued by a small must-use plugin and carried out by a service that watches the queue.
     *
     * The service is started as long as there is a queue, not when the queue changes: a change while it runs would be
     * missed. Saving several things at once starts it often, so systemd must not give up after five starts; the
     * pause in the script keeps it from running in circles.
     */
    private function purgeScript(string $user): string
    {
        return <<<BASH
        cat > /usr/local/bin/{$user}-cache-purge <<'SH'
        #!/bin/bash
        Q=/home/{$user}/cache-purge/queue; C=/home/{$user}/cache
        sleep 0.5
        [ -e "\$Q" ] || exit 0
        mv "\$Q" "\$Q.work" || { sleep 30; exit 1; }
        if grep -qx "ALL" "\$Q.work"; then
            find "\$C" -mindepth 1 -type f -delete
        else
            while IFS= read -r url; do
                rest=\${url#*://}; host=\${rest%%/*}; uri=/\${rest#*/}; [ "\$rest" = "\$host" ] && uri=/
                for method in GET HEAD; do
                    key=\$(printf '%s' "https\${method}\${host}\${uri}" | md5sum | cut -d' ' -f1)
                    rm -f "\$C/\${key:31:1}/\${key:29:2}/\$key"
                done
            done < "\$Q.work"
        fi
        rm -f "\$Q.work"
        SH
        chmod 755 /usr/local/bin/{$user}-cache-purge
        printf '[Unit]\\nDescription=Purge the Nginx page cache of {$user} on request\\nStartLimitIntervalSec=0\\n[Service]\\nType=oneshot\\nExecStart=/usr/local/bin/{$user}-cache-purge\\n' > /etc/systemd/system/{$user}-cache-purge.service
        printf '[Unit]\\nDescription=Watch the page cache purge queue of {$user}\\nStartLimitIntervalSec=0\\n[Path]\\nPathExists=/home/{$user}/cache-purge/queue\\n[Install]\\nWantedBy=multi-user.target\\n' > /etc/systemd/system/{$user}-cache-purge.path
        systemctl daemon-reload && systemctl enable --now {$user}-cache-purge.path >/dev/null 2>&1
        cat > /home/{$user}/vito-mu/vito-page-cache-purge.php <<'PHP'
        <?php
        /**
         * Plugin Name: Page cache purge on Vito
         * Description: Queues the purges of the SpinupWP plugin for the service that owns the Nginx cache files.
         */
        \$queue = static function (string \$line): void {
            @file_put_contents('/home/{$user}/cache-purge/queue', \$line."\\n", FILE_APPEND | LOCK_EX);
        };
        add_action('spinupwp_site_purged', static fn () => \$queue('ALL'));
        add_action('spinupwp_url_purged', static fn (\$url) => \$queue((string) \$url), 10, 1);
        PHP
        chown {$user}:{$user} /home/{$user}/vito-mu/vito-page-cache-purge.php
        BASH;
    }

    /**
     * Get a certificate before DNS points at the server, with a DNS challenge through the connected DNS provider.
     */
    private function ensureCertificate(Site $site, Server $target): string
    {
        if (trim($this->root($target, "[ -f /etc/letsencrypt/live/{$site->domain}/fullchain.pem ] && echo yes || echo no")) === 'yes') {
            return 'A certificate is in place.';
        }

        $this->throughDns($site, $target, $this->wildcard($site) ? $this->certificateNames($site, $target) : $site->hostnames());

        return 'A Let\'s Encrypt certificate was issued through a DNS challenge, before DNS points at the server.';
    }

    /**
     * Issue the certificate of a site again through DNS, whatever it has, and let the vhost use it. This is how a
     * certificate for every name below a domain is renewed: Let's Encrypt gives those out through DNS only.
     *
     * @param  bool  $dropDelegation  Delete a record that hands the challenge to somebody else, such as the one Forge sets for its own renewals.
     * @return list<string>
     */
    public function renewThroughDns(Site $site, Server $target, bool $dropDelegation = false, bool $staging = false): array
    {
        $names = $this->certificateNames($site, $target);
        $lines = [];

        foreach (collect($names)->map(fn (string $name) => '_acme-challenge.'.Str::after($name, '*.'))->unique() as $challenge) {
            foreach (Dns::clients() as $provider => $client) {
                foreach (array_filter($client->records(), fn (array $record) => $record['fqdn'] === $challenge && $record['type'] === 'CNAME') as $record) {
                    if (! $dropDelegation) {
                        throw new StepBlocked("{$challenge} is a CNAME to {$record['value']} at {$provider}: the challenge for this certificate is handed to somebody else, as Forge does for its own renewals. As long as it is there, no certificate can be issued from here. Run the command with --drop-delegation to delete that record; whoever renewed through it can no longer.");
                    }

                    $client->deleteRecord($record);
                    DnsRecord::query()->where('provider', $provider)->where('record_id', $record['record_id'])->delete();
                    $lines[] = "{$challenge}: the CNAME to {$record['value']} was deleted.";
                }
            }
        }

        $this->throughDns($site, $target, $names, renew: true, staging: $staging);

        $live = "/etc/letsencrypt/live/{$site->domain}";
        $carried = self::CARRIED_OVER."/{$site->domain}";
        $state = trim($this->root($target, <<<BASH
        mkdir -p /etc/letsencrypt/renewal-hooks/deploy
        printf '#!/bin/sh\\nsystemctl reload nginx\\n' > /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh && chmod +x /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
        cp -p /etc/nginx/sites-available/{$site->domain} /root/vhost-{$site->domain}.before-certificate
        sed -i 's#{$carried}/#{$live}/#g' /etc/nginx/sites-available/{$site->domain}
        if nginx -t > /dev/null 2>&1; then systemctl reload nginx; rm -rf {$carried} /root/vhost-{$site->domain}.before-certificate; echo "ok \$(openssl x509 -in {$live}/fullchain.pem -noout -enddate | cut -d= -f2)"; else cp -p /root/vhost-{$site->domain}.before-certificate /etc/nginx/sites-available/{$site->domain}; echo refused; fi
        BASH));

        if (! str_starts_with($state, 'ok ')) {
            throw new RuntimeException("The new certificate of {$site->domain} was issued, but the web server does not load with it. The vhost is as it was.");
        }

        $this->root($target, '[ -x '.self::shareHook($site).' ] && '.self::shareHook($site).'; true');

        return [...$lines, 'A certificate for '.implode(', ', $names).' was issued through DNS and the web server answers with it. Valid until '.Carbon::parse(substr($state, 3))->toFormattedDateString().'; it does not renew by itself.'];
    }

    /**
     * Have certbot ask for a certificate with DNS challenges, and answer each challenge with a TXT record at the
     * connected DNS provider. Two names can share one challenge name (a domain and every name below it), so the
     * challenges are told apart by their order.
     *
     * @param  list<string>  $names
     */
    private function throughDns(Site $site, Server $target, array $names, bool $renew = false, bool $staging = false): void
    {
        $hook = "#!/bin/bash\nN=\$(( \$(wc -l < /root/acme/challenges 2> /dev/null || echo 0) + 1 ))\necho \"\$CERTBOT_DOMAIN \$CERTBOT_VALIDATION\" >> /root/acme/challenges\nfor i in \$(seq 1 100); do [ -f \"/root/acme/go-\$N\" ] && exit 0; sleep 3; done; exit 1\n";
        $domains = implode(' ', array_map(fn (string $host) => '-d '.escapeshellarg($host), $names));
        $options = ($renew ? ' --force-renewal' : '').($staging ? ' --test-cert' : '');
        $live = "/etc/letsencrypt/live/{$site->domain}/fullchain.pem";
        $before = trim($this->root($target, "stat -c %Y \$(readlink -f {$live}) 2> /dev/null || echo 0"));

        $this->root($target, "rm -rf /root/acme && mkdir -p /root/acme && cat > /root/acme/auth.sh <<'HOOK'\n{$hook}HOOK\nchmod +x /root/acme/auth.sh\n"
            ."nohup certbot certonly --manual --preferred-challenges dns --manual-auth-hook /root/acme/auth.sh {$domains} --cert-name {$site->domain}{$options} --agree-tos --register-unsafely-without-email --non-interactive > /root/acme/certbot.log 2>&1 &\nsleep 1");

        $created = [];

        try {
            foreach ($names as $index => $host) {
                $line = retry(20, function () use ($target, $index) {
                    $line = trim($this->root($target, 'sed -n '.($index + 1).'p /root/acme/challenges 2>/dev/null || true'));

                    return $line !== '' ? $line : throw new RuntimeException('Let\'s Encrypt did not ask for the DNS challenge: '.Str::limit($this->root($target, 'tail -n 4 /root/acme/certbot.log 2> /dev/null || true'), 300));
                }, 3000);

                [$domain, $value] = explode(' ', $line, 2);
                $provider = DnsRecord::query()->where('fqdn', $site->domain)->get()->first(fn (DnsRecord $record) => Dns::isAuthoritative($record->provider, $record->zone_domain))?->provider
                    ?? throw new StepBlocked("No connected DNS provider serves {$site->domain}, so no certificate can be issued through DNS.");
                $client = Dns::client(Provider::from($provider));
                $created[] = [$client, $client->addTxtRecord("_acme-challenge.{$domain}", $value)];

                Sleep::for(45)->seconds();
                $this->root($target, 'touch /root/acme/go-'.($index + 1));
            }

            retry(20, fn () => (int) trim($this->root($target, "stat -c %Y \$(readlink -f {$live}) 2> /dev/null || echo 0")) > (int) $before
                ? true
                : throw new RuntimeException('Let\'s Encrypt did not issue the certificate: '.Str::limit($this->root($target, 'tail -5 /root/acme/certbot.log'), 300)), 5000);
        } finally {
            foreach ($created as [$client, $record]) {
                rescue(fn () => $client->deleteRecord($record));
            }

            $this->root($target, 'rm -rf /root/acme');
        }
    }

    /**
     * The certificate for a site on a server that was rebuilt in place. The one the site had on its old server is put
     * back from the configuration backup where it is still good, so the site does not depend on Let's Encrypt
     * answering at the moment it comes back. Without it a new one is issued over HTTP.
     *
     * @return array{0: string, 1: string} The directory with fullchain.pem and privkey.pem, and what was done.
     */
    private function certificateInPlace(Site $site, Server $source, Server $target, string $path): array
    {
        $live = "/etc/letsencrypt/live/{$site->domain}";
        $carried = self::CARRIED_OVER."/{$site->domain}";

        $state = trim($this->root($target, "if [ -f {$live}/fullchain.pem ]; then echo own; elif [ -f {$carried}/fullchain.pem ]; then echo carried; else echo none; fi"));

        if ($state === 'own') {
            return [$live, 'A certificate is in place.'];
        }

        $old = ConfigBackup::certificate($source, $site, $this->certificateNames($site, $target));

        if ($state === 'carried') {
            return [$carried, 'The certificate the site had on its old server is in place'.($old ? ', valid until '.$old['expires']->toFormattedDateString() : '').'.'];
        }

        if ($old === null && $this->wildcard($site)) {
            throw new StepBlocked("{$site->domain} answers for every name below it, and the certificate for that is not in the configuration backup of {$source->name} or no longer valid. Such a certificate is only issued through DNS: `php artisan migrator:certificate {$site->domain}` once the site is created on {$target->name}.");
        }

        if ($old === null) {
            return [$live, $this->ensureCertificateOverHttp($site, $target, $path)];
        }

        $this->root($target, "install -d -m 700 {$carried}\ncat > {$carried}/fullchain.pem <<'PEM'\n".trim($old['fullchain'])."\nPEM\n"
            ."cat > {$carried}/privkey.pem <<'PEM'\n".trim($old['privkey'])."\nPEM\nchmod 600 {$carried}/privkey.pem");

        return [$carried, 'The certificate the site had on its old server is in place, valid until '.$old['expires']->toFormattedDateString().'.'];
    }

    /**
     * Ask for a new certificate over HTTP and switch the vhost over to it.
     *
     * @return string|null What was done, or null when Let's Encrypt did not issue it.
     */
    private function replaceCarriedOverCertificate(Site $site, Server $target, string $path): ?string
    {
        if ($this->wildcard($site)) {
            return $this->wildcardLine($site, $target, self::CARRIED_OVER."/{$site->domain}");
        }

        $domains = implode(' ', array_map(fn (string $host) => "-d {$host}", $this->certificateNames($site, $target)));
        $live = "/etc/letsencrypt/live/{$site->domain}";
        $carried = self::CARRIED_OVER."/{$site->domain}";

        $state = trim($this->root($target, <<<BASH
        certbot certonly --webroot -w {$path} {$domains} --cert-name {$site->domain} --non-interactive --agree-tos --register-unsafely-without-email > /root/certbot-{$site->domain}.log 2>&1 || true
        [ -f {$live}/fullchain.pem ] || { echo failed; exit 0; }
        sed -i 's#{$carried}/#{$live}/#g' /etc/nginx/sites-available/{$site->domain}
        nginx -t && systemctl reload nginx && rm -rf {$carried} && echo replaced
        BASH));

        return str_ends_with($state, 'replaced') ? 'A new certificate was issued over HTTP and replaced it; it renews by itself.' : null;
    }

    /**
     * Get a certificate over HTTP. On a server that was rebuilt in place DNS points here already, and the vhost
     * Vito wrote for the new site serves the challenge from the directory of the site.
     */
    private function ensureCertificateOverHttp(Site $site, Server $target, string $path): string
    {
        $domains = implode(' ', array_map(fn (string $host) => "-d {$host}", $this->certificateNames($site, $target)));

        $state = trim($this->root($target, <<<BASH
        if [ -f /etc/letsencrypt/live/{$site->domain}/fullchain.pem ]; then echo present; exit 0; fi
        certbot certonly --webroot -w {$path} {$domains} --cert-name {$site->domain} --non-interactive --agree-tos --register-unsafely-without-email > /root/certbot-{$site->domain}.log 2>&1 || true
        [ -f /etc/letsencrypt/live/{$site->domain}/fullchain.pem ] && echo issued || tail -n 8 /root/certbot-{$site->domain}.log
        BASH));

        return match (true) {
            str_ends_with($state, 'present') => 'A certificate is in place.',
            str_ends_with($state, 'issued') => 'A Let\'s Encrypt certificate was issued over HTTP; it renews by itself.',
            default => throw new RuntimeException("Let's Encrypt did not issue a certificate for ".implode(', ', $this->certificateNames($site, $target)).'. Every one of these names has to point at '.$target->ip_address.'. '.Str::limit($state, 400)),
        };
    }

    /**
     * @param  array<string, mixed>|null  $cache
     * @param  array<string, mixed>  $rules
     * @param  array{ini: array<string, string>}  $probe
     */
    /**
     * What SpinupWP closes on every site: configuration and log files.
     */
    /**
     * Where Vito writes the files it verifies domains with.
     */
    private const VERIFY = '/var/lib/vito/verify';

    private const DENIED = '~ \\.(ini|log|conf|blade.php)$';

    private function vhost(Site $site, string $user, string $path, string $php, ?array $cache, array $rules, array $probe, ?string $certificates = null, bool $protected = false, ?array $routing = null): string
    {
        // What the old vhost tried for a request is kept: a site that somebody set up to answer /about from
        // about.html, or to end in its own 404 page, would otherwise redirect in circles or show nothing.
        $index = $routing['index'] ?? 'index.php index.html';
        $tryFiles = $routing['try_files'] ?? '$uri $uri/ /index.php?$args';
        $errorPage = ($routing['error_page'] ?? null) ? "\n        error_page {$routing['error_page']};" : '';
        $staticFallback = str_contains($tryFiles, 'index.php') ? '/index.php?$args' : '=404';

        // Configuration and log files are never served, as on SpinupWP, and neither is what the old vhost closed.
        $denied = collect([self::DENIED, ...($routing['deny'] ?? [])])->unique()
            ->map(fn (string $location) => "    location {$location} { deny all; }")->implode("\n");

        // A site that answers for every name below its domain does so for its additional names there too.
        $wildcard = $this->wildcard($site);
        $outside = array_values(array_filter($site->additional_domains ?? [], fn (string $host) => ! ($wildcard && str_ends_with($host, ".{$site->domain}"))));
        $aliases = implode(' ', $outside);
        $main = $wildcard ? ".{$site->domain}" : $site->domain;
        $all = implode(' ', $wildcard ? [$main, ...$outside] : $site->hostnames());
        $certificates ??= "/etc/letsencrypt/live/{$site->domain}";
        $ssl = "ssl_certificate {$certificates}/fullchain.pem;\n    ssl_certificate_key {$certificates}/privkey.pem;\n    ssl_protocols TLSv1.2 TLSv1.3;";
        $bodySize = strtolower((string) ($probe['ini']['post_max_size'] ?? '64M'));
        $duration = ($cache['duration'] ?? 1).($cache['duration_unit'] ?? 'h');

        $auth = $protected ? "\n    auth_basic \"Restricted\";\n    auth_basic_user_file /etc/nginx/htpasswd/{$site->domain};" : '';
        $openChallenge = $protected ? ' auth_basic off;' : '';

        // Vito checks that a domain really leads to the site by fetching a file it wrote below this address. Without
        // it the domains of the site stay "pending" in Vito for ever.
        $verification = 'location ^~ /.well-known/vito/ { allow all; auth_basic off; default_type text/plain; add_header Cache-Control "no-store" always; alias '.self::VERIFY.'/; try_files $uri =404; }';

        $hardening = (($rules['xmlrpc_protected'] ?? false) ? "    location = /xmlrpc.php { deny all; }\n" : '')
            .(($rules['uploads_directory_protected'] ?? false) ? "    location ~* ^/wp-content/uploads/.*\\.php\$ { deny all; }\n" : '');

        $cacheDirectives = $cache ? <<<NGX

                fastcgi_cache {$user};
                fastcgi_cache_key "\$scheme\$request_method\$host\${$user}_cache_uri";
                fastcgi_cache_valid 200 301 302 {$duration};
                fastcgi_cache_bypass \${$user}_skip_cache;
                fastcgi_no_cache \${$user}_skip_cache;
                fastcgi_cache_use_stale error timeout updating http_500 http_503;
                fastcgi_cache_lock on;
                fastcgi_ignore_headers Cache-Control Expires;
        NGX : '';

        $aliasServer = $aliases === '' ? '' : <<<NGX

        server {
            listen 443 ssl;
            listen [::]:443 ssl;
            http2 on;
            server_name {$aliases};
            {$ssl}
            return 301 https://{$site->domain}\$request_uri;
        }

        NGX;

        return <<<NGX
        # {$site->domain}. Written by the Vito migrator; vhost generation is switched off
        # for this site in Vito, because Vito has no page cache and no WordPress hardening rules.
        server {
            listen 80;
            listen [::]:80;
            server_name {$all};

            location ^~ /.well-known/acme-challenge/ { root {$path}; allow all; try_files \$uri =404; }
            {$verification}
            location / { return 301 https://{$site->domain}\$request_uri; }
        }
        {$aliasServer}
        server {
            listen 443 ssl;
            listen [::]:443 ssl;
            http2 on;
            server_name {$main};
            root {$path};
            index {$index};
            charset utf-8;
            {$ssl}{$auth}

            access_log /var/log/nginx/{$site->domain}-access.log;
            error_log  /var/log/nginx/{$site->domain}-error.log error;
            client_max_body_size {$bodySize};

            add_header X-Frame-Options "SAMEORIGIN" always;
            add_header X-Content-Type-Options "nosniff" always;
            add_header Referrer-Policy "strict-origin-when-cross-origin" always;
            add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
            add_header Fastcgi-Cache \$upstream_cache_status always;

            location ^~ /.well-known/acme-challenge/ { allow all;{$openChallenge} try_files \$uri =404; }
            {$verification}
            location ~ /\\.(?!well-known).* { deny all; }
        {$denied}
        {$hardening}
            location ~* \\.(?:css|js|jpe?g|png|gif|webp|avif|svg|ico|woff2?|ttf|eot|mp4|webm|pdf)\$ {
                expires 1y;
                access_log off;
                try_files \$uri {$staticFallback};
            }

            location / {
                try_files {$tryFiles};{$errorPage}
            }

            location ~ \\.php\$ {
                try_files \$uri =404;
                fastcgi_pass unix:/run/php/php{$php}-fpm-{$user}.sock;
                fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
                include fastcgi_params;
                fastcgi_hide_header X-Powered-By;
                fastcgi_read_timeout 60s;
                fastcgi_buffers 16 16k;
                fastcgi_buffer_size 32k;
        {$cacheDirectives}
            }
        }
        NGX;
    }

    /**
     * The vhost of a site that passes requests on to an application on the same server, such as one in Docker.
     *
     * @param  array{body: string, served: list<string>}  $proxied
     */
    private function proxyVhost(Site $site, string $path, array $proxied, string $certificates): string
    {
        $wildcard = $this->wildcard($site);
        $extra = $proxied['extra'] ?? [];
        $own = array_merge(...array_column($extra, 'names'), ...[[]]);
        // A site that answers for every name below its domain does so for its additional names too, as before.
        $below = fn (string $host): bool => $wildcard && str_ends_with($host, ".{$site->domain}");
        $all = implode(' ', array_values(array_unique([...($wildcard ? [".{$site->domain}"] : []), ...array_filter($site->hostnames(), fn (string $host) => ! $below($host) && ! ($wildcard && $host === $site->domain)), ...array_filter($own, fn (string $host) => ! $below($host))])));
        $served = implode(' ', [$wildcard ? ".{$site->domain}" : $site->domain, ...array_filter($proxied['served'], fn (string $host) => ! $below($host))]);
        $redirected = implode(' ', array_values(array_filter(array_diff($site->additional_domains ?? [], $proxied['served'], $own), fn (string $host) => ! $below($host))));
        $ssl = "ssl_certificate {$certificates}/fullchain.pem;\n    ssl_certificate_key {$certificates}/privkey.pem;\n    ssl_protocols TLSv1.2 TLSv1.3;";

        // Servers the old file held beside the one of the site: a redirect of one name, a socket server.
        $extraServers = collect($extra)->map(fn (array $block) => "\nserver {\n    listen 443 ssl;\n    listen [::]:443 ssl;\n    http2 on;\n    server_name ".implode(' ', $block['names']).";\n    {$ssl}\n\n    location ^~ /.well-known/acme-challenge/ { root {$path}; allow all; try_files \$uri =404; }\n\n{$block['body']}\n}\n")->implode('');
        $verification = 'location ^~ /.well-known/vito/ { allow all; auth_basic off; default_type text/plain; add_header Cache-Control "no-store" always; alias '.self::VERIFY.'/; try_files $uri =404; }';
        // Not indented: a rule can hold a string of several lines that has to match a response exactly.
        $body = $proxied['body'];

        $aliasServer = $redirected === '' ? '' : <<<NGX

        server {
            listen 443 ssl;
            listen [::]:443 ssl;
            http2 on;
            server_name {$redirected};
            {$ssl}
            return 301 https://{$site->domain}\$request_uri;
        }

        NGX;

        return <<<NGX
        # {$site->domain}. Written by the Vito migrator; vhost generation is switched off for this site in Vito,
        # because the site is served with the rules its vhost held on the old server.
        server {
            listen 80;
            listen [::]:80;
            server_name {$all};

            location ^~ /.well-known/acme-challenge/ { root {$path}; allow all; try_files \$uri =404; }
            {$verification}
            location / { return 301 https://\$host\$request_uri; }
        }
        {$aliasServer}
        server {
            listen 443 ssl;
            listen [::]:443 ssl;
            http2 on;
            server_name {$served};
            root {$path};
            {$ssl}

            access_log /var/log/nginx/{$site->domain}-access.log;
            error_log  /var/log/nginx/{$site->domain}-error.log error;

            location ^~ /.well-known/acme-challenge/ { allow all; try_files \$uri =404; }
            {$verification}
            location ~ /\\.(?!well-known).* { deny all; }

            # From here on: as the vhost of the old server had it.
        {$body}
        }
        {$extraServers}
        NGX;
    }

    /**
     * What lies below a web root, links followed, that the web server cannot read: it would answer "forbidden"
     * for it. PHP sources are read by PHP, as the site user, and do not count; neither does what is hidden.
     *
     * @return list<string> Paths, relative to the web root; at most 20.
     */
    public function unreadable(Server $target, string $root): array
    {
        $output = $this->root($target, <<<BASH
        WEB=\$(awk '\$1 == "user" {gsub(";", "", \$2); print \$2; exit}' /etc/nginx/nginx.conf); WEB=\${WEB:-www-data}
        R={$root}
        [ -d "\$R" ] || exit 0
        sudo -u "\$WEB" find -L "\$R" -xdev \( -name '.*' -prune \) -o \( -name node_modules -prune \) -o \( -name vendor -prune \) -o \( -type d ! -executable -prune -print \) -o \( -type d ! -readable -prune -print \) -o \( -type f ! -readable ! -name '*.php' -print \) 2> /dev/null | head -n 20 | sed "s#^\$R/*#UNREADABLE /#"
        BASH);

        preg_match_all('/^UNREADABLE (.+)$/m', $output, $found);

        return $found[1];
    }

    /**
     * @param  list<string>  $paths
     */
    public static function unreadableLine(array $paths): ?string
    {
        return $paths === [] ? null : '! The web server cannot read '.(count($paths) >= 20 ? 'at least 20 paths' : count($paths).' '.Str::plural('path', count($paths))).' below the web root and answers "forbidden" for them: '
            .implode(', ', array_slice($paths, 0, 5)).(count($paths) > 5 ? ', …' : '').'. They are made for their owner only; give the group read access (chmod g+rX), and where the application makes them that way, let it make them readable.';
    }

    /**
     * Directories the web server serves straight from the storage of the application, through a link in the web
     * root: what the application puts there is opened for the group of the site user the moment it appears. An
     * application that makes a directory per download for its owner only would answer "forbidden" otherwise.
     */
    private function keepReadable(Site $site, Server $target, string $root): ?string
    {
        $unit = "vito-web-readable-{$site->domain}.service";

        $output = $this->root($target, <<<BASH
        export DEBIAN_FRONTEND=noninteractive
        DIRS=""
        for link in \$(find {$root} -maxdepth 1 -type l 2> /dev/null); do
            dir=\$(readlink -f "\$link")
            # Only what lies in the storage of the site, outside the release the link is in.
            case "\$dir" in */storage/*) [ -d "\$dir" ] && DIRS="\$DIRS \$dir";; esac
        done
        [ -n "\$DIRS" ] || { systemctl disable --now {$unit} > /dev/null 2>&1; rm -f /etc/systemd/system/{$unit}; echo "READABLE none"; exit 0; }
        command -v inotifywait > /dev/null || apt-get install -y -q inotify-tools > /dev/null 2>&1
        cat > /usr/local/bin/vito-web-readable <<'SH'
        #!/bin/bash
        # Written by the Vito migrator. The application makes directories below these for their owner only, which
        # was enough where the web server ran as that owner. Here the web server reads through the group of the
        # site user, so what appears is opened for the group at once.
        [ \$# -gt 0 ] || exit 1
        find "\$@" \( -type d ! -perm -g+rx -o -type f ! -perm -g+r \) -exec chmod g+rX {} + 2> /dev/null
        inotifywait -m -r -q -e create -e moved_to -e attrib --format '%w%f' "\$@" | while IFS= read -r path; do
            if [ -d "\$path" ]; then [ "\$(stat -c %A "\$path" 2> /dev/null | cut -c5,7)" = "rx" ] || chmod g+rx "\$path" 2> /dev/null
            elif [ -f "\$path" ]; then [ "\$(stat -c %A "\$path" 2> /dev/null | cut -c5)" = "r" ] || chmod g+r "\$path" 2> /dev/null; fi
        done
        SH
        chmod 755 /usr/local/bin/vito-web-readable
        printf '%s\n' '[Unit]' 'Description=Vito migrator: keep what {$site->domain} offers for download readable for the web server' 'After=local-fs.target' '' '[Service]' "ExecStart=/usr/local/bin/vito-web-readable\$DIRS" 'Restart=always' 'RestartSec=2' '' '[Install]' 'WantedBy=multi-user.target' > /etc/systemd/system/{$unit}
        systemctl daemon-reload && systemctl enable {$unit} > /dev/null 2>&1 && systemctl restart {$unit}
        sleep 1; systemctl is-active --quiet {$unit} && echo "READABLE\$DIRS" || echo "READABLE failed"
        BASH);

        return match (true) {
            str_contains($output, 'READABLE none') => null,
            str_contains($output, 'READABLE failed') => '! The service that keeps the directories the web server serves from the storage of the site readable did not start. Files the application makes for its owner only would answer "forbidden".',
            preg_match('/^READABLE (.+)$/m', $output, $found) === 1 => 'Served by the web server straight from the storage of the site: '.trim($found[1]).'. What the application writes there is opened for the web server as it appears.',
            default => null,
        };
    }

    /**
     * The names of a site a certificate can be asked for on this server. A name that leads to another server of
     * the inventory is answered there: Let's Encrypt would look for the proof on that server and refuse. The site
     * still answers under such a name here, for whoever passes requests on to it.
     *
     * @return list<string>
     */
    public function certificateNames(Site $site, Server $target): array
    {
        // One certificate for every name below the domain; no single name has to lead here for it.
        if ($this->wildcard($site)) {
            return [$site->domain, "*.{$site->domain}", ...array_values(array_filter($site->additional_domains ?? [], fn (string $host) => ! str_ends_with($host, ".{$site->domain}")))];
        }

        return array_values(array_filter($site->hostnames(), function (string $host) use ($site, $target): bool {
            if ($host === $site->domain) {
                return true;
            }

            $addresses = $this->addressesOf($host);

            return $addresses === [] || in_array($target->ip_address, $addresses, true)
                || ! Server::query()->whereIn('ip_address', $addresses)->whereKeyNot($target->id)->exists();
        }));
    }

    /**
     * @return list<string>
     */
    protected function addressesOf(string $host): array
    {
        return rescue(fn () => gethostbynamel($host.'.') ?: [], [], report: false);
    }

    /**
     * An application that uses the certificate of its domain itself, to sign something, names it in its .env by the
     * place where Forge keeps certificates. On Vito only root reads them, so the site user gets a copy in its home
     * directory, the .env names that, and the copy follows whenever the certificate changes.
     */
    private function shareCertificate(Site $site, Server $target, string $user, string $root): ?string
    {
        $hook = self::shareHook($site);
        $php = VitoServices::phpVersion();
        $state = trim($this->root($target, <<<BASH
        APP=\$(readlink -f {$root}/..); [ -f "\$APP/.env" ] || APP=\$(readlink -f {$root})
        ENV=\$(readlink -f "\$APP/.env" 2> /dev/null); [ -f "\$ENV" ] || { echo none; exit 0; }
        H=\$(eval echo ~{$user}); DIR=\$H/certificate
        grep -qE "^[A-Z0-9_]+=.*(/etc/nginx/ssl/|\$DIR/)" "\$ENV" || { echo none; exit 0; }
        mkdir -p \$(dirname {$hook})
        cat > {$hook} <<'HOOK'
        #!/bin/bash
        # Written by the Vito migrator: {$site->domain} uses its certificate itself. Its user gets the one the web server answers with.
        V=/etc/nginx/sites-available/{$site->domain}; DIR=\$(eval echo ~{$user})/certificate
        CRT=\$(grep -m1 -oE 'ssl_certificate[[:space:]]+[^;]+' "\$V" | awk '{print \$2}'); KEY=\$(grep -m1 -oE 'ssl_certificate_key[[:space:]]+[^;]+' "\$V" | awk '{print \$2}')
        [ -f "\$CRT" ] && [ -f "\$KEY" ] || exit 1
        install -d -m 700 -o {$user} -g {$user} "\$DIR"
        install -m 600 -o {$user} -g {$user} "\$CRT" "\$DIR/fullchain.pem" && install -m 600 -o {$user} -g {$user} "\$KEY" "\$DIR/privkey.pem"
        HOOK
        chmod 755 {$hook} && {$hook} || { echo failed; exit 0; }
        if grep -q '/etc/nginx/ssl/' "\$ENV"; then
            sed -i -E "s#/etc/nginx/ssl/[^\"' ]*\.(crt|pem)#\$DIR/fullchain.pem#g; s#/etc/nginx/ssl/[^\"' ]*\.key#\$DIR/privkey.pem#g" "\$ENV"
            [ -f "\$APP/bootstrap/cache/config.php" ] && sudo -u {$user} bash -c "cd \$APP && php{$php} artisan config:cache && (php{$php} artisan horizon:terminate; php{$php} artisan queue:restart)" > /dev/null 2>&1
            systemctl reload php{$php}-fpm
        fi
        echo shared
        BASH));

        return match (true) {
            str_ends_with($state, 'shared') => "The application uses the certificate of its domain itself. Its user has a copy in ~{$user}/certificate, named in the .env; it follows when the certificate changes.",
            str_ends_with($state, 'failed') => '! The application names the certificate of its domain in its .env, and its user could not be given a copy. What it signs with it fails.',
            default => null,
        };
    }

    /**
     * Two applications that ran as one user on the old server and as one user each here: where one runs artisan
     * commands of the other, it named the directory of the other in its .env. It gets a directory of its own with
     * nothing but an `artisan` that runs the command as the user of the other application, which it may do for that
     * program alone. The other one may write where this one keeps its files: results of such commands go there.
     *
     * @param  list<array<string, mixed>>  $neighbours
     * @return list<string>
     */
    public function bridge(Site $site, Server $target, string $user, string $path, array $neighbours): array
    {
        $lines = [];
        $php = VitoServices::phpVersion();

        foreach ($neighbours as $other) {
            $old = preg_quote($other['directory'], '#');
            $name = preg_replace('/[^A-Za-z0-9-]/', '-', "{$site->domain}-{$other['domain']}");
            $program = "/usr/local/bin/vito-artisan-{$other['domain']}";

            $state = trim($this->root($target, <<<BASH
            ENV=\$(readlink -f {$path}/.env 2> /dev/null); [ -f "\$ENV" ] || { echo none; exit 0; }
            H=\$(eval echo ~{$user}); SHIM=\$H/neighbours/{$other['domain']}
            grep -qE "^[A-Z0-9_]+=[\"']?({$old}|\$SHIM)/" "\$ENV" || { echo none; exit 0; }
            [ -f {$other['served']}/artisan ] || { echo missing; exit 0; }
            cat > {$program} <<'PROGRAM'
            #!/bin/bash
            # Written by the Vito migrator: artisan of {$other['domain']}, for applications that may run it as its user.
            umask 0002
            cd {$other['served']} && exec /usr/bin/php{$php} artisan "\$@"
            PROGRAM
            chmod 755 {$program} && chown root:root {$program}
            echo '{$user} ALL=({$other['user']}) NOPASSWD: {$program}' > /etc/sudoers.d/{$name}.new
            chmod 440 /etc/sudoers.d/{$name}.new
            visudo -cqf /etc/sudoers.d/{$name}.new > /dev/null 2>&1 || { rm -f /etc/sudoers.d/{$name}.new; echo failed; exit 0; }
            mv /etc/sudoers.d/{$name}.new /etc/sudoers.d/{$name}
            install -d -o {$user} -g {$user} -m 750 "\$H/neighbours" "\$SHIM"
            cat > "\$SHIM/artisan" <<'SHIM'
            <?php
            // Written by the Vito migrator: runs artisan of {$other['domain']} as the user of that application.
            pcntl_exec('/usr/bin/sudo', ['-n', '-u', '{$other['user']}', '{$program}', ...array_slice(\$argv, 1)]);
            fwrite(STDERR, "artisan of {$other['domain']} could not be started\\n");
            exit(1);
            SHIM
            chown {$user}:{$user} "\$SHIM/artisan"
            command -v setfacl > /dev/null 2>&1 || apt-get install -y -q acl > /dev/null 2>&1
            STORE=\$(readlink -f {$path}/storage); D=\$STORE
            while [ "\$D" != /home ] && [ "\$D" != / ]; do setfacl -m u:{$other['user']}:x "\$D"; D=\$(dirname "\$D"); done
            [ -d "\$STORE/app" ] && setfacl -R -m u:{$other['user']}:rwX,d:u:{$other['user']}:rwX,d:u:{$user}:rwX "\$STORE/app"
            if grep -qE "^[A-Z0-9_]+=[\"']?{$old}/" "\$ENV"; then
                sed -i -E "s#^([A-Z0-9_]+=[\"']?){$old}(/current)?/#\\1\$SHIM/#" "\$ENV"
                [ -f {$path}/bootstrap/cache/config.php ] && sudo -u {$user} bash -c "cd {$path} && php{$php} artisan config:cache" > /dev/null 2>&1
                systemctl reload php{$php}-fpm
            fi
            sudo -u {$user} php{$php} "\$SHIM/artisan" --version 2> /dev/null | grep -q Laravel && echo bridged || echo failed
            BASH));

            $lines[] = match (true) {
                str_ends_with($state, 'bridged') => "{$site->domain} runs commands of {$other['domain']}: it does so through {$program}, as the user {$other['user']}, as before under one user.",
                str_ends_with($state, 'missing') => "! {$site->domain} runs commands of {$other['domain']}, which is not in place here yet. Set that site up, then run this step again.",
                str_ends_with($state, 'failed') => "! {$site->domain} runs commands of {$other['domain']}, and that does not work here. Look at {$program} and /etc/sudoers.d/{$name}.",
                default => null,
            };
        }

        return array_values(array_filter($lines));
    }

    private static function shareHook(Site $site): string
    {
        return "/etc/letsencrypt/renewal-hooks/deploy/share-certificate-{$site->domain}.sh";
    }

    /**
     * Whether the site answers for every name below its domain.
     */
    public function wildcard(Site $site): bool
    {
        return SetupItem::query()->where('site_id', $site->id)->where('key', 'wildcards')->exists();
    }

    /**
     * What to know about the certificate of a site that answers for every name below its domain. Let's Encrypt
     * issues such a certificate only through DNS, so it is not asked for by the web server.
     */
    private function wildcardLine(Site $site, Server $target, string $certificates): string
    {
        $end = trim($this->root($target, "openssl x509 -in {$certificates}/fullchain.pem -noout -enddate 2>/dev/null | cut -d= -f2"));
        $until = $end !== '' ? Carbon::parse($end)->toFormattedDateString() : 'an unknown date';

        return str_starts_with($certificates, self::CARRIED_OVER)
            ? "! The certificate for {$site->domain} and every name below it is the one of the old server, valid until {$until}. It does not renew by itself: before then, run `php artisan migrator:certificate {$site->domain}`, which issues a new one through DNS."
            : "The certificate for {$site->domain} and every name below it is valid until {$until}. It was issued through DNS from this machine and does not renew by itself: run `php artisan migrator:certificate {$site->domain}` before then.";
    }

    /**
     * A PHP-FPM pool somebody made on the old server beside the pool of the panel, for a part of a site that runs
     * with settings of its own. It listens where it did, so the vhost finds it; it runs as the user that owns the
     * code it serves, and the web server of this machine may talk to it.
     *
     * @param  array<string, string>  $paths
     * @param  list<array{directory: string, paths: array<string, string>, socket: string, user: string}>  $neighbours
     */
    private function carryPool(Server $source, Server $target, string $socket, ?string $directory, array $paths, array $neighbours, string $user, string $php): string
    {
        $pool = ConfigBackup::pool($source, $socket)
            ?? throw new StepBlocked("The vhost hands requests to a PHP pool of its own at {$socket}, and the file of that pool is not in the configuration backup of {$source->name}: only root can read it there. ".self::poolCommand($source));

        $owner = collect($neighbours)->first(fn (array $neighbour) => $directory !== null && collect($neighbour['paths'])->contains(fn (string $new) => str_starts_with($directory, rtrim($new, '/'))))['user'] ?? $user;
        $content = str_replace(array_keys($paths), array_values($paths), $pool['content']);
        $content = (string) preg_replace(['/^(\s*user\s*=\s*).*$/m', '/^(\s*group\s*=\s*).*$/m', '/^(\s*listen\.(?:owner|group)\s*=\s*).*$/m'], ['${1}'.$owner, '${1}'.$owner, '${1}__WEB__'], $content);
        $file = "/etc/php/{$php}/fpm/pool.d/{$pool['name']}.conf";

        $state = trim($this->root($target, <<<BASH
        WEB=\$(awk '\$1 == "user" {gsub(";", "", \$2); print \$2; exit}' /etc/nginx/nginx.conf); WEB=\${WEB:-www-data}
        [ -f {$file} ] && cp -p {$file} {$file}.before
        ( umask 077; sed "s/__WEB__/\$WEB/" > {$file} ) <<'POOL'
        {$content}
        POOL
        if php-fpm{$php} -t > /dev/null 2>&1; then systemctl reload php{$php}-fpm; rm -f {$file}.before; echo ok; else php-fpm{$php} -t 2>&1 | tail -n 3; rm -f {$file}; [ -f {$file}.before ] && mv {$file}.before {$file}; echo refused; fi
        BASH));

        return str_ends_with($state, 'ok')
            ? "PHP: the pool \"{$pool['name']}\" of the old server is in place again. It listens at {$socket} as before and runs as {$owner}, with the settings and the environment it had."
            : throw new RuntimeException("PHP does not accept the pool \"{$pool['name']}\" of the old server: ".Str::limit($state, 300));
    }

    /**
     * The command that makes the pools only root can read on a Forge server readable for the copy.
     */
    public static function poolCommand(Server $source): string
    {
        $user = TransferScript::loginUser($source->panel);

        // The directory itself stays the user's: the migration writes into it later.
        return "Run on {$source->name} as {$user}, it asks for the sudo password: `mkdir -p ~/.vito-migrator && sudo sh -c 'for f in /etc/php/*/fpm/pool.d/*.conf; do install -D -m 600 \"\$f\" \"/home/{$user}/.vito-migrator\$f\"; done; chown -R {$user}:{$user} /home/{$user}/.vito-migrator'` Then copy the site again.";
    }

    private function root(Server $server, string $script): string
    {
        return $this->ssh($server, TransferScript::loginUser(Panel::Vito), 'sudo bash -s', $script);
    }

    private function ssh(Server $server, string $user, string $command, string $input): string
    {
        return Process::timeout(600)->input($input)->run([
            'ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', '-o', 'StrictHostKeyChecking=accept-new',
            '-p', (string) $server->ssh_port, "{$user}@{$server->ip_address}", $command,
        ])->throw()->output();
    }
}
