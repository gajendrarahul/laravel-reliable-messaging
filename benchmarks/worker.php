<?php

declare(strict_types=1);

/*
 * One benchmark process (docs/testing/performance-testing.md). Started by bench.php, never by hand.
 *
 *     php worker.php <role> <server> <directory> <json options>
 *
 * It connects, creates "<directory>/ready-<pid>", waits for "<directory>/go" so that all processes
 * start together, then works until it is sent SIGTERM and prints one line of JSON. The driver measures
 * from the database, not from what the processes say, so that every scenario is read the same way.
 *
 * Roles
 *   record  Messaging::transaction(insert a business row + record) in a loop. Options: payload_bytes.
 *   work    OutboxWorker against a transport that answers at once (no network). Options: batch, status, config,
 *           fail_percent (answer 503 to this share of the sends).
 *   claim   Claims, and settles what it claimed with one UPDATE, timing only the claim. Options: batch.
 *           The times go to "<directory>/claims-<pid>.csv", in milliseconds.
 *
 * It answers every send at once with a transport of its own, uses the test fake for DNS (the sends are not what is being measured) and
 * the testbench application, as the tests' own worker does.
 */

use Gajendrarahul\ReliableMessaging\Application\Dispatch\OutboxWorker;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Laravel\MessagingManager;
use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Testing\StaticDnsResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Arr;
use Orchestra\Testbench\Foundation\Application;

require dirname(__DIR__).'/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? null;
assert(is_array($arguments));
[$role, $server, $directory, $subject] = array_map(
    static fn (mixed $argument): string => is_string($argument) ? $argument : '',
    array_values(array_slice($arguments, 1, 4)),
) + ['', '', '', ''];

try {
    $options = json_decode($subject, true);
    $options = is_array($options) ? $options : [];
    $app = Application::create();

    // Settings that differ from the defaults, as {"config": {"circuit_breaker.enabled": false}}. They go on
    // top of the package's own file, before the provider boots and validates them.
    if (is_array($options['config'] ?? null)) {
        $settings = require dirname(__DIR__).'/config/reliable-messaging.php';

        foreach ($options['config'] as $key => $value) {
            Arr::set($settings, (string) $key, $value);
        }

        $app->make(Repository::class)->set('reliable-messaging', $settings);
    }

    $app->register(ReliableMessagingServiceProvider::class);
    $app->make(Repository::class)->set('database.connections.lrm', TestServers::connection($server));
    $app->make(Repository::class)->set('database.default', 'lrm');
    $app->make(Repository::class)->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    $database = $app->make(DatabaseManager::class)->connection('lrm');
    $database->getPdo();

    touch($directory.'/ready-'.getmypid());
    $deadline = microtime(true) + 120;

    while (! file_exists($directory.'/go')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('The start signal never came.');
        }

        usleep(1000);
        clearstatcache();
    }

    $stop = new StopSignal;
    $stop->listen();
    $integer = static fn (string $name, int $default): int => is_int($options[$name] ?? null) ? $options[$name] : $default;
    $tenant = new TenantContext(TenantContext::DEFAULT_TENANT, 'lrm');

    $result = match ($role) {
        'record' => (static function () use ($app, $database, $stop, $integer): array {
            $messaging = $app->make(MessagingManager::class);
            // About this many bytes once encoded; the body is not compressible by the database.
            $filler = bin2hex(random_bytes(max(1, intdiv($integer('payload_bytes', 1024), 2))));
            $recorded = 0;

            while (! $stop->requested()) {
                $messaging->transaction(static function () use ($messaging, $database, $filler, &$recorded): void {
                    // The business row that the message is recorded with.
                    $database->table('bench_orders')->insert(['total' => 1]);
                    $messaging->record(new SampleEvent(aggregateId: (string) $recorded, payload: ['filler' => $filler]));
                    $recorded++;
                });
            }

            return ['recorded' => $recorded];
        })(),
        'work' => (static function () use ($app, $stop, $integer): array {
            $status = $integer('status', 200);
            $failing = $integer('fail_percent', 0);
            // Answers at once and remembers nothing. The test FakeTransport keeps every request it is given,
            // which grows without end over a long run and would be read as the worker leaking.
            $transport = new class($status, $failing) implements TransportDriver
            {
                public function __construct(private readonly int $status, private readonly int $failing) {}

                public function name(): string
                {
                    return 'benchmark';
                }

                public function send(TransportRequest $request): TransportResult
                {
                    return TransportResult::response($this->failing > 0 && mt_rand(1, 100) <= $this->failing ? 503 : $this->status);
                }
            };
            $app->instance(TransportDriver::class, $transport);
            $app->instance(DnsResolver::class, new StaticDnsResolver);
            $summary = $app->make(OutboxWorker::class)->run(
                new WorkerOptions(batch: $integer('batch', 10), sleepMinMs: 20, sleepMaxMs: 100, memoryMb: 4096, recoveryIntervalSeconds: 0),
                $stop,
            );

            return ['processed' => $summary->processed, 'peak_memory_bytes' => memory_get_peak_usage(true)];
        })(),
        'claim' => (static function () use ($app, $database, $stop, $integer, $tenant, $directory): array {
            $strategy = $app->make(ClaimStrategyFactory::class)->for($tenant);
            $file = fopen($directory.'/claims-'.getmypid().'.csv', 'w');
            assert($file !== false);
            $claimed = 0;

            while (! $stop->requested()) {
                $started = hrtime(true);
                $batch = $strategy->claim($tenant, ClaimTarget::Deliveries, new ClaimRequest($integer('batch', 10), 60, 'bench-'.getmypid()));
                $elapsed = (hrtime(true) - $started) / 1_000_000;

                if ($batch->deliveries === []) {
                    break;
                }

                fwrite($file, sprintf("%.3f\n", $elapsed));
                $ids = array_map(static fn ($delivery): string => $delivery->id->value, $batch->deliveries);
                // Settle what was claimed, so that the next claim is not slowed by the rows in flight.
                $database->table('outbox_deliveries')->whereIn('id', $ids)->update([
                    'status' => 'delivered', 'lease_token' => null, 'lease_expires_at' => null, 'claimed_at' => null, 'leased_by' => null,
                ]);
                $claimed += count($ids);
            }

            fclose($file);

            return ['claimed' => $claimed];
        })(),
        default => throw new InvalidArgumentException("Unknown role {$role}."),
    };
} catch (Throwable $e) {
    $result = ['error' => $e::class.': '.$e->getMessage()];
}

echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
