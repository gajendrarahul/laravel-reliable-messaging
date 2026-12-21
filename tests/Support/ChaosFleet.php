<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

/**
 * A fleet of worker.php processes where any of them can be killed with SIGKILL at any moment and is
 * replaced by a new one, as a supervisor would. Each runs a role of DispatchRoles: "chaos" unless told
 * otherwise.
 */
final class ChaosFleet
{
    /** @var array<int, array{process: resource, pid: int, index: int}> */
    private array $running = [];

    /** @var list<int> */
    private array $killed = [];

    /** @var list<string> */
    private array $unexpected = [];

    private int $started = 0;

    private readonly string $directory;

    /**
     * @param  array<string, mixed>  $options  what the chaos role is told (seed, config, sendMs)
     */
    public function __construct(
        private readonly string $server,
        private readonly array $options,
        private readonly int $size,
        private readonly string $role = 'chaos',
    ) {
        $this->directory = sys_get_temp_dir().'/lrm-chaos-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
        // The start signal: new processes do not wait for each other.
        touch($this->directory.'/go');
    }

    public function __destruct()
    {
        foreach ($this->running as $worker) {
            proc_terminate($worker['process'], SIGKILL);
            proc_close($worker['process']);
        }

        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        @rmdir($this->directory);
    }

    /** Starts processes until there are as many as the fleet should have. */
    public function topUp(): void
    {
        $this->reap();

        while (count($this->running) < $this->size) {
            $index = $this->started++;
            $process = proc_open(
                [PHP_BINARY, __DIR__.'/worker.php', $this->role, $this->server, $this->directory, json_encode($this->options, JSON_THROW_ON_ERROR)],
                [1 => ['file', "{$this->directory}/out-{$index}", 'w'], 2 => ['file', "{$this->directory}/err-{$index}", 'w']],
                $pipes,
            );

            if ($process === false) {
                throw new \RuntimeException('Could not start a worker.');
            }

            $pid = proc_get_status($process)['pid'];
            $this->running[$pid] = ['process' => $process, 'pid' => $pid, 'index' => $index];
        }
    }

    /** Kills one process, chosen at random, with no warning. */
    public function killOne(): void
    {
        $this->reap();

        if ($this->running === []) {
            return;
        }

        $pids = array_keys($this->running);
        $pid = $pids[array_rand($pids)];
        posix_kill($pid, SIGKILL);
        $this->killed[] = $pid;
        // Wait for it, so it is reaped as killed and not mistaken for a crash.
        proc_close($this->running[$pid]['process']);
        unset($this->running[$pid]);
    }

    public function kills(): int
    {
        return count($this->killed);
    }

    /**
     * Processes that ended without being killed, with what they printed.
     *
     * @return list<string>
     */
    public function unexpectedExits(): array
    {
        $this->reap();

        return $this->unexpected;
    }

    /** Asks every process to stop (SIGTERM) and waits for them. */
    public function stop(int $seconds = 60): void
    {
        foreach ($this->running as $worker) {
            posix_kill($worker['pid'], SIGTERM);
        }

        $deadline = microtime(true) + $seconds;

        while ($this->running !== [] && microtime(true) < $deadline) {
            $this->reap(true);
            usleep(50_000);
        }

        foreach ($this->running as $worker) {
            $this->unexpected[] = "process {$worker['pid']} did not stop within {$seconds} seconds";
            posix_kill($worker['pid'], SIGKILL);
        }
    }

    /**
     * Every delivery id the endpoint was sent, from all the processes that ever ran.
     *
     * @return array<string, int> delivery id => how many times it was sent
     */
    public function sent(): array
    {
        $sent = [];

        foreach (glob($this->directory.'/sent-*') ?: [] as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $id) {
                $sent[$id] = ($sent[$id] ?? 0) + 1;
            }
        }

        return $sent;
    }

    private function reap(bool $stopping = false): void
    {
        foreach ($this->running as $pid => $worker) {
            $status = proc_get_status($worker['process']);

            if ($status['running']) {
                continue;
            }

            // A process that stopped because it was told to exits with 0 and prints its summary. One that
            // was started a moment before and had not yet set up its handler is ended by SIGTERM itself.
            $asked = $stopping && ($status['exitcode'] === 0 || ($status['signaled'] && $status['termsig'] === SIGTERM));

            if (! $asked) {
                $this->unexpected[] = "process {$pid} exited with {$status['exitcode']}: "
                    .trim((string) file_get_contents("{$this->directory}/out-{$worker['index']}")).' '
                    .trim((string) file_get_contents("{$this->directory}/err-{$worker['index']}"));
            }

            proc_close($worker['process']);
            unset($this->running[$pid]);
        }
    }
}
