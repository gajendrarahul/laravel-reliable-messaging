<?php

declare(strict_types=1);

/*
 * The benchmark harness (docs/testing/performance-testing.md).
 *
 *     php benchmarks/bench.php <scenario>... [--server=pgsql18] [--window=15] [--warmup=5] [--repeats=3]
 *                              [--out=benchmarks/results/<date>-<env>] [--terminal=1000000] [--deliveries=200000]
 *
 * Scenarios: b1 (record), b3 (deliver, with b4: lock waits and deadlocks sampled during it), b7 (retry
 * overhead), b11 (claim latency with terminal rows), b12 (prune), b6 (memory). Each writes its rows to
 * "<out>/<server>-results.csv"; environment.json and the EXPLAIN plans are written beside them.
 *
 * Every figure is read from the database or from the operating system by this process, never from what a
 * benchmark process says about itself. The scenarios that are not here are listed in benchmarks/README.md.
 * It destroys the data of the test database (lrm_test) it is pointed at.
 */

use Gajendrarahul\ReliableMessaging\Application\Dispatch\LeaseRecovery;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Tests\Support\DeadlockCounter;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Orchestra\Testbench\Foundation\Application;
use Ramsey\Uuid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

final class Bench
{
    /** @var list<array{string, string, int, string, float, string}> scenario, configuration, repeat, metric, value, unit */
    private array $rows = [];

    private readonly Connection $db;

    private readonly Illuminate\Contracts\Foundation\Application $app;

    private readonly bool $postgres;

    private ?MySqlConnection $admin = null;

    /** @var array<string, list<int>> process ids by fleet directory, so that a failed run leaves none behind */
    private array $running = [];

    /** @var list<string> */
    private array $endpoints = [];

    public function __construct(
        private readonly string $server,
        private readonly string $out,
        private readonly int $window,
        private readonly int $warmup,
        private readonly int $repeats,
    ) {
        $this->app = Application::create();
        $this->app->register(ReliableMessagingServiceProvider::class);
        $this->app->make(Repository::class)->set('database.connections.lrm', TestServers::connection($server));
        $this->app->make(Repository::class)->set('database.default', 'lrm');
        $this->app->make(Repository::class)->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $this->db = $this->app->make(DatabaseManager::class)->connection('lrm');
        $this->postgres = $this->db->getDriverName() === 'pgsql';
        @mkdir($out, 0775, true);
        register_shutdown_function(function (): void {
            foreach ($this->running as $pids) {
                foreach ($pids as $pid) {
                    posix_kill($pid, SIGKILL);
                }
            }
        });
    }

    // ---------------------------------------------------------------- scenarios

    /** B1 and B2: messages recorded per second, and deliveries planned (messages x endpoints). */
    public function b1(): void
    {
        $configurations = [];

        foreach ([1, 4, 16] as $processes) {
            $configurations[] = [$processes, 1, 1024];
        }

        foreach ([0, 10, 50] as $endpoints) {
            $configurations[] = [4, $endpoints, 1024];
        }

        foreach ([16 * 1024, 240 * 1024] as $payload) {
            $configurations[] = [4, 1, $payload];
        }

        foreach ($configurations as [$processes, $endpoints, $payload]) {
            $name = "processes={$processes} endpoints={$endpoints} payload_kib=".intdiv($payload, 1024);

            for ($repeat = 1; $repeat <= $this->repeats; $repeat++) {
                $this->reset($endpoints);
                $fleet = $this->start($processes, 'record', ['payload_bytes' => $payload]);
                $rate = $this->measure($fleet, fn (): int => $this->scalar('SELECT COUNT(*) FROM outbox_messages'));
                $this->stop($fleet);
                $planned = $this->scalar('SELECT COUNT(*) FROM outbox_deliveries');
                $messages = $this->scalar('SELECT COUNT(*) FROM outbox_messages');
                $this->note('b1', $name, $repeat, 'messages_per_second', $rate, 'msg/s');
                $this->note('b2', $name, $repeat, 'deliveries_planned_per_second', $messages > 0 ? $rate * $planned / $messages : 0.0, 'deliveries/s');
            }
        }
    }

    /** B3 and B4: deliveries processed per second, and what the database was doing meanwhile. */
    public function b3(int $backlog): void
    {
        $configurations = [];

        foreach ([1, 4, 8, 16, 32] as $workers) {
            $configurations[] = [$workers, 10];
        }

        foreach ([1, 50] as $batch) {
            $configurations[] = [4, $batch];
        }

        foreach ($configurations as [$workers, $batch]) {
            $this->deliver("workers={$workers} batch={$batch}", $workers, $batch, 0, $backlog, 'b3');
        }
    }

    /** B7: the same with half of the sends answered 503, which reschedules them. */
    public function b7(int $backlog): void
    {
        // With the circuit breaker on, 50% failures open it within a few attempts and the endpoint is left
        // alone, which is the breaker working and not the cost of a retry. So the retry cost is measured
        // with it off, and the breaker's effect is shown on its own.
        $off = ['circuit_breaker.enabled' => false];
        $this->deliver('workers=8 batch=10 failing=0% breaker=off', 8, 10, 0, $backlog, 'b7', $off);
        $this->deliver('workers=8 batch=10 failing=50% breaker=off', 8, 10, 50, $backlog, 'b7', $off);
        $this->deliver('workers=8 batch=10 failing=50% breaker=on', 8, 10, 50, $backlog, 'b7');
    }

    /** B11 and S15: the claim query's latency with 8 workers, 10,000 pending rows, and N terminal rows. */
    public function b11(int $terminal): void
    {
        foreach ([0, $terminal] as $rows) {
            $name = "workers=8 batch=10 terminal_rows={$rows} pending=10000";

            for ($repeat = 1; $repeat <= $this->repeats; $repeat++) {
                $this->reset(4);
                $this->seed($rows, 'terminal', 'terminal');
                $this->seed(10_000, 'pending', 'pending-'.$repeat);
                $this->analyze();

                if ($repeat === 1) {
                    $this->explain($rows);
                }

                $fleet = $this->start(8, 'claim', ['batch' => 10]);
                $started = microtime(true);
                $this->waitForExit($fleet, 300);
                $seconds = microtime(true) - $started;
                $samples = [];

                foreach (glob($fleet['directory'].'/claims-*.csv') ?: [] as $file) {
                    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                        $samples[] = (float) $line;
                    }
                }

                sort($samples);
                file_put_contents("{$this->out}/{$this->server}-claim-latency-{$rows}-{$repeat}.csv", "milliseconds\n".implode("\n", array_map(static fn (float $v): string => sprintf('%.3f', $v), $samples))."\n");
                $this->stop($fleet);

                foreach (['p50' => 0.50, 'p95' => 0.95, 'p99' => 0.99] as $label => $quantile) {
                    $this->note('b11', $name, $repeat, "claim_{$label}", $samples === [] ? -1.0 : $samples[(int) min(count($samples) - 1, floor($quantile * count($samples)))], 'ms');
                }

                $this->note('b11', $name, $repeat, 'claims', (float) count($samples), 'claims');
                $this->note('b11', $name, $repeat, 'claims_per_second', count($samples) / max($seconds, 0.001), 'claims/s');
            }
        }
    }

    /** B12: the prune command over N finished messages, each with a delivery and an attempt. */
    public function b12(int $terminal): void
    {
        $this->reset(4);
        $this->seed($terminal, 'terminal', 'terminal');
        $this->analyze();
        $kernel = $this->app->make(Kernel::class);
        $started = microtime(true);
        $exit = $kernel->call('outbox:prune', ['--delivered-days' => 1, '--chunk' => 1000, '--sleep-ms' => 0, '--max-runtime' => 3600, '--all-tenants' => true]);
        $seconds = microtime(true) - $started;
        $left = $this->scalar('SELECT COUNT(*) FROM outbox_messages');
        $deleted = $terminal - $left;
        $name = "terminal_rows={$terminal} chunk=1000 sleep_ms=0";
        $this->note('b12', $name, 1, 'exit_code', (float) $exit, 'code');
        $this->note('b12', $name, 1, 'messages_deleted', (float) $deleted, 'messages');
        $this->note('b12', $name, 1, 'messages_per_second', $deleted / max($seconds, 0.001), 'msg/s');
        file_put_contents("{$this->out}/{$this->server}-prune-output.txt", $kernel->output());
    }

    /** B6 and S16: the resident memory of one worker over N deliveries, sampled every 10 seconds. */
    public function b6(int $deliveries): void
    {
        $this->reset(4);
        $this->seed($deliveries, 'pending', 'pending-memory');
        $this->analyze();
        $fleet = $this->start(1, 'work', ['batch' => 50]);
        $pid = proc_get_status($fleet['processes'][0])['pid'];
        $series = [];
        $started = microtime(true);
        $cap = (int) (getenv('LRM_BENCH_MEMORY_MAX_SECONDS') ?: 7200);

        while (microtime(true) - $started < $cap) {
            sleep(10);
            $done = $this->scalar("SELECT COUNT(*) FROM outbox_deliveries WHERE status = 'delivered'");
            $series[] = [round(microtime(true) - $started), $done, $this->residentKib($pid), $this->virtualKib($pid)];

            if ($done >= $deliveries) {
                break;
            }
        }

        $dead = $this->scalar("SELECT COUNT(*) FROM outbox_deliveries WHERE status = 'dead_lettered'");
        $this->stop($fleet);

        if ($dead > 0) {
            throw new RuntimeException("{$dead} deliveries dead-lettered: the memory figures would not be those of deliveries.");
        }

        $csv = "seconds,delivered,rss_kib,vsz_kib\n";

        foreach ($series as $row) {
            $csv .= implode(',', $row)."\n";
        }

        file_put_contents("{$this->out}/{$this->server}-memory-series.csv", $csv);
        $done = $series === [] ? 0 : $series[count($series) - 1][1];
        $name = "workers=1 batch=50 deliveries={$deliveries}";
        $this->note('b6', $name, 1, 'delivered', (float) $done, 'deliveries');
        // Growth is read from the first sample at 10% of the planned deliveries (the process is warm) to the last one.
        $after = array_values(array_filter($series, static fn (array $row): bool => $row[1] >= 0.1 * $deliveries));

        if (count($after) >= 2) {
            $first = $after[0];
            $last = $after[count($after) - 1];
            $this->note('b6', $name, 1, 'rss_at_10_percent', (float) $first[2], 'KiB');
            $this->note('b6', $name, 1, 'rss_at_end', (float) $last[2], 'KiB');
            $this->note('b6', $name, 1, 'rss_growth', 100 * ($last[2] - $first[2]) / max($first[2], 1), '%');
            $this->note('b6', $name, 1, 'deliveries_between_the_samples', (float) ($last[1] - $first[1]), 'deliveries');
        }
    }

    // ---------------------------------------------------------------- output

    public function finish(): void
    {
        $file = "{$this->out}/{$this->server}-results.csv";
        $new = ! file_exists($file);
        $handle = fopen($file, 'a');
        assert($handle !== false);

        if ($new) {
            fputcsv($handle, ['scenario', 'configuration', 'repeat', 'metric', 'value', 'unit'], escape: '');
        }

        foreach ($this->rows as $row) {
            fputcsv($handle, [$row[0], $row[1], $row[2], $row[3], sprintf('%.3f', $row[4]), $row[5]], escape: '');
        }

        fclose($handle);
        $this->rows = [];
    }

    public function environment(): void
    {
        $file = "{$this->out}/environment-{$this->server}.json";
        $cpu = '';

        foreach (file('/proc/cpuinfo', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_starts_with($line, 'model name')) {
                $cpu = trim(substr($line, strpos($line, ':') + 1));
                break;
            }
        }

        preg_match('/MemTotal:\s+(\d+)/', (string) file_get_contents('/proc/meminfo'), $memory);
        $settings = $this->postgres
            ? $this->values('SELECT name, setting FROM pg_settings WHERE name IN (\'shared_buffers\', \'max_connections\', \'synchronous_commit\', \'fsync\', \'full_page_writes\', \'autovacuum\', \'wal_level\', \'max_wal_size\', \'checkpoint_timeout\', \'work_mem\', \'effective_cache_size\')')
            : $this->mysqlSettings();
        $durable = $this->postgres
            ? ($settings['synchronous_commit'] ?? '') === 'on' && ($settings['fsync'] ?? '') === 'on'
            : ($settings['innodb_flush_log_at_trx_commit'] ?? '') === '1' && ($settings['sync_binlog'] ?? '') === '1';
        $image = trim((string) shell_exec('docker ps --format "{{.Image}}" --filter "publish='.(TestServers::connection($this->server)['port']).'" 2>/dev/null'));
        $digest = $image === '' ? '' : trim((string) shell_exec('docker image inspect --format "{{.Id}}" '.escapeshellarg($image).' 2>/dev/null'));
        $git = static fn (string $arguments): string => trim((string) shell_exec('git -C '.escapeshellarg(dirname(__DIR__)).' '.$arguments.' 2>/dev/null'));
        $composer = json_decode((string) file_get_contents(dirname(__DIR__).'/composer.lock'), true);
        $laravel = '';

        foreach (is_array($composer) ? ($composer['packages-dev'] ?? []) + ($composer['packages'] ?? []) : [] as $package) {
            if (is_array($package) && ($package['name'] ?? '') === 'laravel/framework') {
                $laravel = (string) $package['version'];
            }
        }

        file_put_contents($file, json_encode([
            'captured_at' => gmdate('c'),
            'git_sha' => $git('rev-parse HEAD'),
            'git_dirty' => $git('status --porcelain') !== '',
            'hardware' => [
                'cpu' => $cpu, 'logical_cores' => (int) trim((string) shell_exec('nproc')),
                'memory_kib' => (int) ($memory[1] ?? 0),
                'disk' => 'not detectable from inside WSL2 (a virtual disk file); not an NVMe device as the plan requires',
                'same_host_for_database_and_workers' => true,
            ],
            'os' => php_uname(),
            'php' => [
                'version' => PHP_VERSION, 'benchmark_processes_run_with' => '-d opcache.enable_cli=1 (opcache on, JIT off)', 'jit' => ini_get('opcache.jit'),
                'extensions' => get_loaded_extensions(),
            ],
            'laravel' => $laravel,
            'database' => [
                'server' => $this->server,
                'version' => (string) $this->scalarString($this->postgres ? 'SHOW server_version' : 'SELECT VERSION()'),
                'container_image' => $image, 'container_image_id' => $digest,
                'settings' => $settings,
                'production_durability_defaults' => $durable,
            ],
            'data_directory' => 'the test container keeps its data directory on a RAM-backed tmpfs of about 3.8 GB (docker-compose.test.yml), so no write waits for a physical disk and fsync costs next to nothing. Commit latency on a real disk is NOT measured.',
            'network' => 'database and workers on one host over the loopback interface; the transport is an in-process fake that answers at once, so the network and TLS are not measured',
            'parameters' => ['window_seconds' => $this->window, 'warmup_seconds' => $this->warmup, 'repeats' => $this->repeats],
            'reduced_from_the_plan' => 'the plan asks for a 60 s warm-up, a 5 minute window, 3 repeats and 10M terminal rows; see benchmarks/README.md',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

        if (! $durable) {
            fwrite(STDERR, "WARNING: the database does not run with its production durability settings. The results are invalid.\n");
        }
    }

    // ---------------------------------------------------------------- the pieces

    /**
     * @param  array<string, mixed>  $config
     */
    private function deliver(string $name, int $workers, int $batch, int $failing, int $backlog, string $scenario, array $config = []): void
    {
        for ($repeat = 1; $repeat <= $this->repeats; $repeat++) {
            $this->reset(4);
            $this->seed($backlog, 'pending', 'pending');
            $this->analyze();
            $deadlocks = DeadlockCounter::read($this->db, $this->server);
            $fleet = $this->start($workers, 'work', ['batch' => $batch, 'fail_percent' => $failing, 'config' => $config]);
            $waiting = [];
            $rate = $this->measure($fleet, fn (): int => $this->scalar('SELECT COUNT(*) FROM outbox_attempts'), function () use (&$waiting): void {
                $waiting[] = $this->lockWaiters();
            });
            $pending = $this->scalar("SELECT COUNT(*) FROM outbox_deliveries WHERE status = 'pending' AND available_at <= ".($this->postgres ? 'now()' : 'UTC_TIMESTAMP(6)'));
            $delivered = $this->scalar("SELECT COUNT(*) FROM outbox_deliveries WHERE status = 'delivered'");
            $dead = $this->scalar("SELECT COUNT(*) FROM outbox_deliveries WHERE status = 'dead_lettered'");
            $this->stop($fleet);
            $this->note($scenario, $name, $repeat, 'delivered_when_the_window_ended', (float) $delivered, 'deliveries');
            $this->note($scenario, $name, $repeat, 'dead_lettered_when_the_window_ended', (float) $dead, 'deliveries');

            // A benchmark of deliveries in which the deliveries fail is not a benchmark of deliveries.
            if ($failing === 0 && ($delivered === 0 || $dead > 0)) {
                throw new RuntimeException("The deliveries did not succeed: {$delivered} delivered, {$dead} dead-lettered. The figures would mean nothing.");
            }

            $this->note($scenario, $name, $repeat, 'attempts_per_second', $rate, 'attempts/s');
            $this->note($scenario, $name, $repeat, 'backlog_left_when_the_window_ended', (float) $pending, 'deliveries');

            if ($scenario === 'b3') {
                $this->note('b4', $name, $repeat, 'sessions_waiting_for_a_lock_mean', $waiting === [] ? 0.0 : array_sum($waiting) / count($waiting), 'sessions');
                $this->note('b4', $name, $repeat, 'sessions_waiting_for_a_lock_max', $waiting === [] ? 0.0 : (float) max($waiting), 'sessions');
                $this->note('b4', $name, $repeat, 'deadlocks', (float) (DeadlockCounter::read($this->db, $this->server) - $deadlocks), 'deadlocks');
            }
        }
    }

    /**
     * Counts what the processes have produced once the warm-up is over, and again when the window is over.
     *
     * @param  array{directory: string, processes: list<resource>}  $fleet
     * @param  callable(): int  $count
     */
    private function measure(array $fleet, callable $count, ?callable $each = null): float
    {
        $this->sleepWhile($this->warmup, $fleet, $each);
        $before = $count();
        $started = microtime(true);
        $this->sleepWhile($this->window, $fleet, $each);
        $after = $count();

        return ($after - $before) / max(microtime(true) - $started, 0.001);
    }

    /**
     * @param  array{directory: string, processes: list<resource>}  $fleet
     */
    private function sleepWhile(int $seconds, array $fleet, ?callable $each): void
    {
        $until = microtime(true) + $seconds;

        while (microtime(true) < $until) {
            foreach ($fleet['processes'] as $process) {
                if (! proc_get_status($process)['running']) {
                    throw new RuntimeException('A benchmark process ended during the run: '.implode(' | ', array_map(static fn (string $f): string => trim((string) file_get_contents($f)), glob($fleet['directory'].'/out-*') ?: [])));
                }
            }

            if ($each !== null) {
                $each();
            }

            $this->purgeBinaryLogs();
            usleep(1_000_000);
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{directory: string, processes: list<resource>}
     */
    private function start(int $count, string $role, array $options): array
    {
        $directory = sys_get_temp_dir().'/lrm-bench-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $processes = [];

        for ($i = 0; $i < $count; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-d', 'opcache.enable_cli=1', __DIR__.'/worker.php', $role, $this->server, $directory, json_encode($options, JSON_THROW_ON_ERROR)],
                [1 => ['file', "{$directory}/out-{$i}", 'w'], 2 => ['file', "{$directory}/err-{$i}", 'w']],
                $pipes,
            ) ?: throw new RuntimeException('Could not start a benchmark process.');
            $processes[] = $process;
        }

        $deadline = microtime(true) + 120;

        while (count(glob($directory.'/ready-*') ?: []) < $count) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('The benchmark processes did not become ready.');
            }

            usleep(20_000);
        }

        touch($directory.'/go');

        $this->running[$directory] = array_map(static fn ($process): int => proc_get_status($process)['pid'], $processes);

        return ['directory' => $directory, 'processes' => $processes];
    }

    /**
     * @param  array{directory: string, processes: list<resource>}  $fleet
     */
    private function stop(array $fleet): void
    {
        unset($this->running[$fleet['directory']]);

        foreach ($fleet['processes'] as $process) {
            $status = proc_get_status($process);

            if ($status['running']) {
                posix_kill($status['pid'], SIGTERM);
            }
        }

        $deadline = microtime(true) + 120;

        foreach ($fleet['processes'] as $process) {
            while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(50_000);
            }

            if (proc_get_status($process)['running']) {
                posix_kill(proc_get_status($process)['pid'], SIGKILL);
            }

            proc_close($process);
        }

        foreach (glob($fleet['directory'].'/out-*') ?: [] as $file) {
            $output = trim((string) file_get_contents($file));

            if (str_contains($output, '"error"')) {
                throw new RuntimeException('A benchmark process failed: '.$output);
            }
        }
    }

    /**
     * @param  array{directory: string, processes: list<resource>}  $fleet
     */
    private function waitForExit(array $fleet, int $seconds): void
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            $running = array_filter($fleet['processes'], static fn ($process): bool => proc_get_status($process)['running']);

            if ($running === []) {
                return;
            }

            usleep(100_000);
        }

        throw new RuntimeException('The benchmark processes did not finish.');
    }

    /** An empty schema, the endpoints, and the table the recording benchmark writes its business rows to. */
    private function reset(int $endpoints): void
    {
        $this->db->getSchemaBuilder()->dropAllTables();

        if (! $this->postgres) {
            // Smaller log files, so that the purge can give the space back during a run (not a durability setting).
            $this->mysqlAdmin()->statement('SET GLOBAL max_binlog_size = 134217728');
            $this->mysqlAdmin()->statement('RESET BINARY LOGS AND GTIDS');
        }

        $directory = sys_get_temp_dir().'/lrm-bench-migrations-'.getmypid();
        @mkdir($directory, 0700, true);

        foreach (glob(ReliableMessagingServiceProvider::migrationsPath().'/*.php.stub') ?: [] as $stub) {
            copy($stub, $directory.'/'.basename($stub, '.stub'));
        }

        $kernel = $this->app->make(Kernel::class);

        if ($kernel->call('migrate', ['--database' => 'lrm', '--path' => [$directory], '--realpath' => true, '--force' => true]) !== 0) {
            throw new RuntimeException($kernel->output());
        }

        $this->db->getSchemaBuilder()->create('bench_orders', static function (Blueprint $table): void {
            $table->id();
            $table->integer('total');
        });
        $this->endpoints = [];
        // A secret that the workers can decrypt (they use the same application key), as a real endpoint has.
        // Without one every delivery dead-letters with secret_decrypt_failed before anything is sent.
        $secret = $this->app->make(SecretCipher::class)->encrypt(new SigningSecret('whsec_'.base64_encode(str_repeat('b', 32))));

        for ($i = 0; $i < $endpoints; $i++) {
            $id = Uuid::uuid7()->toString();
            $this->endpoints[] = $id;
            $this->db->table('webhook_endpoints')->insert([
                'id' => $id, 'tenant_id' => 'default', 'name' => 'endpoint-'.$id, 'url' => 'https://example.test/hook',
                'event_types' => '["*"]', 'secret_encrypted' => $secret,
            ]);
        }
    }

    /**
     * Rows made by the database itself: $count messages, each with a delivery to the first endpoint.
     * "terminal" ones are delivered, with an attempt, and finished long ago. "pending" ones are due.
     * The ids are derived from a hash so that the statements need no client round trips.
     */
    private function seed(int $count, string $kind, string $tag): void
    {
        if ($count <= 0) {
            return;
        }

        $endpoint = $this->endpoints[0] ?? throw new RuntimeException('Seeding needs an endpoint.');
        $terminal = $kind === 'terminal';
        $uuid = fn (string $prefix): string => $this->postgres
            ? "md5('{$prefix}-{$tag}-' || n::text)::uuid"
            : "CONCAT_WS('-', SUBSTR(MD5(CONCAT('{$prefix}-{$tag}-', n)), 1, 8), SUBSTR(MD5(CONCAT('{$prefix}-{$tag}-', n)), 9, 4), SUBSTR(MD5(CONCAT('{$prefix}-{$tag}-', n)), 13, 4), SUBSTR(MD5(CONCAT('{$prefix}-{$tag}-', n)), 17, 4), SUBSTR(MD5(CONCAT('{$prefix}-{$tag}-', n)), 21, 12))";
        $series = $this->postgres ? "FROM generate_series(1, {$count}) AS g(n)" : 'FROM seq';
        $with = $this->postgres ? '' : 'WITH RECURSIVE seq (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq WHERE n < '.$count.') ';

        if (! $this->postgres) {
            $this->db->statement('SET SESSION cte_max_recursion_depth = '.($count + 10));
        }

        $this->db->statement("INSERT INTO outbox_messages (id, tenant_id, producer, event_type, aggregate_type, aggregate_id, payload, payload_hash, payload_bytes, correlation_id, occurred_at, status, completed_at, updated_at)
            {$with}SELECT {$uuid('m')}, 'default', 'app', 'order.placed', 'order', '1', '{}', '".str_repeat('a', 64)."', 2, 'correlation', '2026-01-01 00:00:00', ".($terminal ? "'completed', '2026-01-01 00:00:00', '2026-01-01 00:00:00'" : "'pending', NULL, '2026-01-01 00:00:00'")." {$series}");
        $this->db->statement("INSERT INTO outbox_deliveries (id, tenant_id, message_id, endpoint_id, max_attempts, available_at, endpoint_config_version, status, attempt_count, delivered_at)
            {$with}SELECT {$uuid('d')}, 'default', {$uuid('m')}, '{$endpoint}', 12, '2026-01-01 00:00:00', 1, ".($terminal ? "'delivered', 1, '2026-01-01 00:00:00'" : "'pending', 0, NULL")." {$series}");

        $this->purgeBinaryLogs();

        if ($terminal) {
            $this->db->statement("INSERT INTO outbox_attempts (id, tenant_id, delivery_id, attempt_number, outcome, worker_id, endpoint_config_version, started_at)
                {$with}SELECT {$uuid('a')}, 'default', {$uuid('d')}, 1, 'delivered', 'worker-a', 1, '2026-01-01 00:00:00' {$series}");
        }
    }

    private function analyze(): void
    {
        foreach (['outbox_messages', 'outbox_deliveries', 'outbox_attempts'] as $table) {
            $this->db->statement(($this->postgres ? 'ANALYZE ' : 'ANALYZE TABLE ').$table);
        }
    }

    /** The plans of the claim, the recovery and the dead-letter queries, as the product issues them. */
    private function explain(int $terminal): void
    {
        $tenant = new TenantContext(TenantContext::DEFAULT_TENANT, 'lrm');
        $captured = [];
        $this->db->listen(static function (QueryExecuted $query) use (&$captured): void {
            $captured[] = $query;
        });

        $mark = count($captured);
        $this->app->make(ClaimStrategyFactory::class)->for($tenant)->claim($tenant, ClaimTarget::Deliveries, new ClaimRequest(10, 60, 'explain'));
        $claim = array_slice($captured, $mark);
        $this->db->table('outbox_deliveries')->where('status', 'in_flight')->update(['lease_expires_at' => '2000-01-01 00:00:00']);
        $mark = count($captured);
        $this->app->make(LeaseRecovery::class)->recover($tenant, new RecoveryRequest(100));
        $recovery = array_slice($captured, $mark);
        $mark = count($captured);
        $this->db->table('outbox_deliveries')->where('status', 'dead_lettered')->orderBy('dead_lettered_at')->limit(50)->get();
        $dlq = array_slice($captured, $mark);

        $text = "# EXPLAIN plans with {$terminal} terminal rows and 10000 pending rows on {$this->server}\n";

        $seen = [];

        foreach (['claim' => $claim, 'recovery' => $recovery, 'dead_letter_listing' => $dlq] as $label => $queries) {
            foreach ($queries as $query) {
                // Statements that read or change deliveries, each once. The ones about a single row by id are not interesting.
                if (! preg_match('/^\s*(select|update|delete|with)\b/i', $query->sql) || ! str_contains($query->sql, 'outbox_deliveries') || isset($seen[$label.$query->sql]) || str_contains($query->sql, 'group by "status"')) {
                    continue;
                }

                $seen[$label.$query->sql] = true;

                try {
                    $plan = (array) $this->db->selectOne(($this->postgres ? 'EXPLAIN (FORMAT JSON) ' : 'EXPLAIN FORMAT=JSON ').$query->sql, $query->bindings);
                    $text .= "\n## {$label}\n{$query->sql}\n".(string) (array_values($plan)[0] ?? '')."\n";
                } catch (Throwable $e) {
                    $text .= "\n## {$label}\n{$query->sql}\ncannot be explained: {$e->getMessage()}\n";
                }
            }
        }

        file_put_contents("{$this->out}/{$this->server}-explain-{$terminal}.txt", $text);
        $this->db->table('outbox_deliveries')->where('status', 'in_flight')->update(['status' => 'pending', 'lease_token' => null, 'lease_expires_at' => null, 'claimed_at' => null, 'leased_by' => null]);
    }

    /**
     * The test servers keep their data on a RAM-backed filesystem of about 3.8 GB, and MySQL writes a binary
     * log as well. What has been closed is not needed by any benchmark, so it is removed as the run goes.
     */
    private function purgeBinaryLogs(): void
    {
        if ($this->postgres) {
            return;
        }

        $this->mysqlAdmin()->statement('PURGE BINARY LOGS BEFORE NOW()');
    }

    private function mysqlAdmin(): MySqlConnection
    {
        return $this->admin ??= new MySqlConnection((new MySqlConnector)->connect(TestServers::connection($this->server, 'lrm_test', 'root', 'root')), 'lrm_test');
    }

    private function lockWaiters(): int
    {
        if ($this->postgres) {
            return $this->scalar("SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'");
        }

        return (int) ((array) $this->mysqlAdmin()->selectOne('SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits'))['n'];
    }

    /**
     * @return array<string, string>
     */
    private function mysqlSettings(): array
    {
        $admin = $this->mysqlAdmin();
        $values = [];

        foreach (['innodb_buffer_pool_size', 'innodb_flush_log_at_trx_commit', 'binlog_format', 'sync_binlog', 'max_connections', 'innodb_flush_method', 'innodb_log_file_size', 'innodb_redo_log_capacity', 'transaction_isolation'] as $name) {
            $row = (array) ($admin->selectOne('SELECT @@GLOBAL.'.$name.' AS value') ?? []);
            $values[$name] = (string) ($row['value'] ?? '');
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    private function values(string $sql): array
    {
        $values = [];

        foreach ($this->db->select($sql) as $row) {
            $row = (array) $row;
            $values[(string) $row['name']] = (string) $row['setting'];
        }

        return $values;
    }

    private function scalar(string $sql): int
    {
        return (int) array_values((array) $this->db->selectOne($sql))[0];
    }

    private function scalarString(string $sql): string
    {
        return (string) array_values((array) $this->db->selectOne($sql))[0];
    }

    private function residentKib(int $pid): int
    {
        return preg_match('/VmRSS:\s+(\d+)/', (string) @file_get_contents("/proc/{$pid}/status"), $m) ? (int) $m[1] : 0;
    }

    private function virtualKib(int $pid): int
    {
        return preg_match('/VmSize:\s+(\d+)/', (string) @file_get_contents("/proc/{$pid}/status"), $m) ? (int) $m[1] : 0;
    }

    private function note(string $scenario, string $configuration, int $repeat, string $metric, float $value, string $unit): void
    {
        $this->rows[] = [$scenario, $configuration, $repeat, $metric, $value, $unit];
        fwrite(STDOUT, sprintf("%-4s %-52s #%d %-38s %14.3f %s\n", $scenario, $configuration, $repeat, $metric, $value, $unit));
    }
}

// ---------------------------------------------------------------- command line

$arguments = array_slice($_SERVER['argv'] ?? [], 1);
$options = [];
$scenarios = [];

foreach ($arguments as $argument) {
    if (is_string($argument) && str_starts_with($argument, '--')) {
        [$key, $value] = explode('=', substr($argument, 2), 2) + [1 => '1'];
        $options[$key] = $value;
    } else {
        $scenarios[] = (string) $argument;
    }
}

$server = $options['server'] ?? 'pgsql18';
$out = $options['out'] ?? dirname(__DIR__).'/benchmarks/results/'.gmdate('Y-m-d').'-'.$server;
$bench = new Bench($server, $out, (int) ($options['window'] ?? 15), (int) ($options['warmup'] ?? 5), (int) ($options['repeats'] ?? 3));
$bench->environment();

foreach ($scenarios as $scenario) {
    match ($scenario) {
        'b1' => $bench->b1(),
        'b3' => $bench->b3((int) ($options['backlog'] ?? 100_000)),
        'b7' => $bench->b7((int) ($options['backlog'] ?? 100_000)),
        'b11' => $bench->b11((int) ($options['terminal'] ?? 1_000_000)),
        'b12' => $bench->b12((int) ($options['terminal'] ?? 1_000_000)),
        'b6' => $bench->b6((int) ($options['deliveries'] ?? 200_000)),
        default => throw new InvalidArgumentException("Unknown scenario {$scenario}."),
    };
    $bench->finish();
}
