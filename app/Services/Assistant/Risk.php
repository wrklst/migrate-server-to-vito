<?php

namespace App\Services\Assistant;

/**
 * Whether an action the agent wants to take is risky enough to ask the user even in auto mode, and why.
 *
 * Claude Code's own auto mode let `sudo rm -rf` on a production server through without asking when this was built,
 * so auto mode here is the normal prompts answered by this class: what is not risky is allowed, what is risky goes to
 * the user with the reason. The rules of AGENTS.md decide what is risky: deleting, DNS, taking sites offline, pushing,
 * deploying, the destructive steps of the migration. When in doubt a pattern asks rather than not.
 */
class Risk
{
    /**
     * Patterns in a command, with what they mean.
     *
     * @var array<string, string>
     */
    private const array COMMANDS = [
        '/\b(rm|rmdir|unlink|shred|srm)\b/' => 'deletes files',
        '/\b(dd|mkfs(\.\w+)?|fdisk|parted|wipefs)\b/' => 'writes to a disk directly',
        '/\btruncate\b/i' => 'empties files or tables',
        '/\b(drop|truncate)\s+(database|table|schema|user)\b|\bdelete\s+from\b/i' => 'deletes data in a database',
        '/\bwp\s+db\s+(drop|reset|import|clean)\b/' => 'replaces or deletes a WordPress database',
        '/\bwp\s+(post|user|plugin|theme|site|comment|term|media|option)\s+(delete|uninstall|destroy|empty)\b/' => 'deletes in WordPress',
        '/\bsearch-replace\b(?!.*--dry-run)/' => 'rewrites a database',
        '/\b(migrate:(fresh|reset|rollback|refresh)|db:wipe)\b/' => 'resets a database',
        '/-X\s*(DELETE|PUT|PATCH)\b|--request\s+(DELETE|PUT|PATCH)\b|->(delete|put|patch)\(/i' => 'changes something through an API',
        '/\bgit\s+(push|reset\s+--hard|clean|checkout\s+--|restore|rebase|branch\s+-D)\b/' => 'changes the repository beyond this machine, or throws work away',
        '/--force\b|--confirm\b/' => 'forces or confirms a destructive step',
        '/\bmigrator:(step|plan:discard|plan:create|standin|certificate|connect)\b/' => 'runs a step of the migration',
        '/\badmin:(deploy|mode)\b/' => 'deploys a live site or switches the mode',
        '/\b(userdel|groupdel|deluser|delgroup|passwd|chpasswd|visudo)\b/' => 'changes users or passwords on a server',
        '/\bcrontab\s+-[re]\b/' => 'replaces a crontab',
        '/\b(kill|pkill|killall)\b/' => 'stops processes',
        '/\b(reboot|shutdown|halt|poweroff)\b/' => 'restarts or stops a machine',
        '/\b(systemctl|service)\b.*\b(stop|disable|mask|restart|kill)\b/' => 'stops or restarts a service',
        '/\bsupervisorctl\s+(stop|remove|restart|shutdown)\b/' => 'stops a worker',
        '/\b(ufw|iptables|nft)\b/' => 'changes the firewall',
        '/\b(dns|bunny|cloudflare|nameserver)\b/i' => 'may change DNS',
        '/\bcertbot\s+(delete|revoke)\b/' => 'removes a certificate',
        '/\bdocker\s+(rm|rmi|kill|stop)\b|\bdocker\s+(volume|image|system|container|network)\s+(rm|prune)\b|\bcompose\s+down\b/' => 'removes containers or their data',
        '/\b(chmod|chown)\s+-R\b/' => 'changes the rights of many files',
        '/>\s*\/(etc|var|home|root|usr)\//' => 'overwrites a file on the system',
        '/\bmv\s+.*\s\/(etc|var|home|root|usr)\//' => 'moves files on the system',
    ];

    /**
     * Why this needs the user's word, or null where auto mode may allow it.
     *
     * @param  array<string, mixed>  $input
     */
    public static function reason(string $tool, array $input): ?string
    {
        if (in_array($tool, ['Bash', 'Shell'], true)) {
            $command = (string) ($input['command'] ?? '');

            foreach (self::COMMANDS as $pattern => $meaning) {
                if (preg_match($pattern, $command) === 1) {
                    return 'It '.$meaning.'.';
                }
            }

            return null;
        }

        if (in_array($tool, ['Edit', 'MultiEdit', 'Write', 'NotebookEdit'], true)) {
            $path = (string) ($input['file_path'] ?? $input['notebook_path'] ?? '');
            $real = realpath(dirname($path)) ?: dirname($path);

            if (! str_starts_with($real.'/', base_path().'/')) {
                return 'It changes a file outside this project.';
            }

            if (preg_match('#/\.env(\.|$)|/AGENTS(\.local)?\.md$|/\.git/#', $path) === 1) {
                return 'It changes the settings, the rules or the git data of this project.';
            }
        }

        return null;
    }
}
