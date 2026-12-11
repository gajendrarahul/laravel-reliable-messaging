<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

/** Several copies of worker.php that start working at the same moment. */
final class WorkerProcesses
{
    private const TIMEOUT_SECONDS = 60;

    /**
     * @param  list<resource>  $processes
     */
    private function __construct(
        private readonly string $directory,
        private array $processes,
        private readonly int $count,
    ) {}

    /** Starts the workers and returns once they have all begun working. */
    public static function start(int $count, string $role, string $server, string $subject = ''): self
    {
        $directory = sys_get_temp_dir().'/lrm-workers-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $workers = new self($directory, [], $count);

        for ($i = 0; $i < $count; $i++) {
            $process = proc_open(
                [PHP_BINARY, __DIR__.'/worker.php', $role, $server, $directory, $subject],
                [1 => ['file', "{$directory}/out-{$i}", 'w'], 2 => ['file', "{$directory}/err-{$i}", 'w']],
                $pipes,
            );

            if ($process === false) {
                throw new \RuntimeException('Could not start a worker.');
            }

            $workers->processes[] = $process;
        }

        // A worker that failed early never becomes ready, so also stop when all have exited.
        $workers->waitUntil(fn (): bool => $workers->marked('ready') === $count || ! $workers->isRunning());
        touch($directory.'/go');
        $workers->waitUntil(fn (): bool => $workers->marked('working') === $count || ! $workers->isRunning());

        return $workers;
    }

    /**
     * @return list<array<array-key, mixed>> what each worker printed
     */
    public static function run(int $count, string $role, string $server, string $subject = ''): array
    {
        return self::start($count, $role, $server, $subject)->results();
    }

    /** Waits until a worker creates the named file, or all of them have exited. */
    public function waitForFile(string $name): void
    {
        $this->waitUntil(fn (): bool => file_exists("{$this->directory}/{$name}") || ! $this->isRunning());

        if (! file_exists("{$this->directory}/{$name}")) {
            throw new \RuntimeException("The workers exited without creating {$name}: ".json_encode($this->results()));
        }
    }

    /** Lets a worker that is waiting for the named file carry on. */
    public function createFile(string $name): void
    {
        touch("{$this->directory}/{$name}");
    }

    public function signal(int $signal): void
    {
        foreach ($this->processes as $process) {
            $status = proc_get_status($process);

            if ($status['running']) {
                posix_kill($status['pid'], $signal);
            }
        }
    }

    public function isRunning(): bool
    {
        foreach ($this->processes as $process) {
            if (proc_get_status($process)['running']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Waits for every worker, then cleans up.
     *
     * @return list<array<array-key, mixed>>
     */
    public function results(): array
    {
        $this->waitUntil(fn (): bool => ! $this->isRunning());
        $results = [];

        for ($i = 0; $i < $this->count; $i++) {
            $output = trim((string) file_get_contents("{$this->directory}/out-{$i}"));
            $result = json_decode($output, true);
            $results[] = is_array($result)
                ? $result
                : ['error' => $output.file_get_contents("{$this->directory}/err-{$i}")];
        }

        return $results;
    }

    public function __destruct()
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }

        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        @rmdir($this->directory);
    }

    private function marked(string $marker): int
    {
        return count(glob("{$this->directory}/{$marker}-*") ?: []);
    }

    /**
     * @param  \Closure(): bool  $condition
     */
    private function waitUntil(\Closure $condition): void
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
