<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

/** Runs worker.php several times at once and returns what each one printed. */
final class WorkerProcesses
{
    private const TIMEOUT_SECONDS = 60;

    /**
     * @return list<array<array-key, mixed>>
     */
    public static function run(int $count, string $role, string $server): array
    {
        $directory = sys_get_temp_dir().'/lrm-workers-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $processes = [];

        try {
            for ($i = 0; $i < $count; $i++) {
                $process = proc_open(
                    [PHP_BINARY, __DIR__.'/worker.php', $role, $server, $directory],
                    [1 => ['file', "{$directory}/out-{$i}", 'w'], 2 => ['file', "{$directory}/err-{$i}", 'w']],
                    $pipes,
                );

                if ($process === false) {
                    throw new \RuntimeException('Could not start a worker.');
                }

                $processes[] = $process;
            }

            // A worker that failed early never becomes ready, so also stop when all have exited.
            self::waitUntil(static fn (): bool => count(glob($directory.'/ready-*') ?: []) === $count
                || self::running($processes) === 0);
            touch($directory.'/go');
            self::waitUntil(static fn (): bool => self::running($processes) === 0);

            $results = [];

            for ($i = 0; $i < $count; $i++) {
                $output = trim((string) file_get_contents("{$directory}/out-{$i}"));
                $result = json_decode($output, true);
                $results[] = is_array($result)
                    ? $result
                    : ['error' => $output.file_get_contents("{$directory}/err-{$i}")];
            }

            return $results;
        } finally {
            foreach ($processes as $process) {
                proc_terminate($process);
                proc_close($process);
            }

            array_map(unlink(...), glob($directory.'/*') ?: []);
            rmdir($directory);
        }
    }

    /**
     * @param  list<resource>  $processes
     */
    private static function running(array $processes): int
    {
        return count(array_filter($processes, static fn ($process): bool => proc_get_status($process)['running']));
    }

    /**
     * @param  \Closure(): bool  $condition
     */
    private static function waitUntil(\Closure $condition): void
    {
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;

        while (! $condition()) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('The workers did not finish in time.');
            }

            usleep(10_000);
            clearstatcache();
        }
    }
}
