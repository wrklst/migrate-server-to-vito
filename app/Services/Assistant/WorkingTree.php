<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Process;

/**
 * The changes in this project's repository that are not committed yet, as the assistant page shows them next to the
 * conversation: what the agent changed, and what is still to be committed. Only reads.
 */
class WorkingTree
{
    /** A diff longer than this is cut on the page; the whole one is in git. */
    private const int MAX_DIFF = 60000;

    public function __construct(private ?string $path = null) {}

    /**
     * @return array{branch: ?string, ahead: int, files: list<array{path: string, status: string, diff: string}>}|null Null where the project is no git repository.
     */
    public function changes(): ?array
    {
        $status = $this->git(['status', '--porcelain=v1', '--branch', '--untracked-files=all']);

        if ($status === null) {
            return null;
        }

        $lines = array_values(array_filter(explode("\n", $status), fn (string $line): bool => $line !== ''));
        $head = str_starts_with($lines[0] ?? '', '## ') ? array_shift($lines) : '';
        preg_match('/^## ([^.\s]+)/', $head, $branch);
        preg_match('/ahead (\d+)/', $head, $ahead);

        $files = array_map(function (string $line): array {
            $code = substr($line, 0, 2);
            $path = substr($line, 3);
            $path = str_contains($path, ' -> ') ? substr($path, strrpos($path, ' -> ') + 4) : $path;
            $untracked = $code === '??';

            $diff = $untracked
                ? (string) $this->git(['diff', '--no-color', '--no-index', '--', '/dev/null', $path], allowFailure: true)
                : (string) $this->git(['diff', '--no-color', 'HEAD', '--', $path]);

            return [
                'path' => $path,
                'status' => match (true) {
                    $untracked, str_contains($code, 'A') => 'added',
                    str_contains($code, 'D') => 'deleted',
                    str_contains($code, 'R') => 'renamed',
                    default => 'modified',
                },
                'diff' => mb_strlen($diff) > self::MAX_DIFF ? mb_substr($diff, 0, self::MAX_DIFF)."\n…" : $diff,
            ];
        }, $lines);

        return ['branch' => $branch[1] ?? null, 'ahead' => (int) ($ahead[1] ?? 0), 'files' => $files];
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(array $arguments, bool $allowFailure = false): ?string
    {
        $result = Process::path($this->path ?? base_path())->env(Environment::variables())->timeout(20)->run(['git', ...$arguments]);

        // "git diff --no-index" ends with 1 when there is a difference, which is what is asked for.
        return $result->successful() || $allowFailure ? $result->output() : null;
    }
}
