<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\LeaseRecovery;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\OutboxWorker;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Contracts\AttemptRepository;
use Gajendrarahul\ReliableMessaging\Contracts\AuditLog;
use Gajendrarahul\ReliableMessaging\Contracts\CircuitBreaker;
use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Contracts\WorkerDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Audit\AuditEntry;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResultKind;
use Gajendrarahul\ReliableMessaging\Infrastructure\Http\HttpTransportDriver;
use Gajendrarahul\ReliableMessaging\Laravel\MessagingManager;
use Gajendrarahul\ReliableMessaging\Testing\FakeTransport;
use Gajendrarahul\ReliableMessaging\Testing\StaticDnsResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\LoopbackGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;

/**
 * What a worker.php process does in the dispatch tests. Options:
 *
 * - batch   claim size
 * - sendMs  how long each send takes; "jitter" picks a random time up to it
 * - hold    the first send waits until the test creates "release"
 * - status  answer every send with this HTTP status instead of 200
 * - endpoint  probe: the endpoint whose circuit breaker is asked
 * - die     "send" kills the process while sending; "record" kills it inside
 *           the transaction that stores the result
 * - http    path of a certificate authority: send over real HTTP, and die as
 *           soon as the receiver has accepted the request
 * - dieAtAudit   replay: killed while writing this audit entry
 * - dieAtDelete  prune: killed after deleting the deliveries of this chunk
 */
final class DispatchRoles
{
    /**
     * @param  array<array-key, mixed>  $options
     */
    public function __construct(
        private readonly Application $app,
        private readonly Connection $database,
        private readonly string $directory,
        private readonly array $options,
    ) {}

    /**
     * Claims until nothing is left, without sending.
     *
     * @return array{claimed: list<string>}
     */
    public function claimLoop(): array
    {
        $claimed = [];

        do {
            $batch = $this->claim();
            array_push($claimed, ...$batch);
        } while ($batch !== []);

        return ['claimed' => $claimed];
    }

    /**
     * One claim, timed.
     *
     * @return array{claimed: list<string>, ms: float}
     */
    public function claimOnce(): array
    {
        // The capability check is not part of what is being timed.
        $this->app->make(WorkerDatabase::class)->prepare($this->tenant());
        $started = hrtime(true);
        $claimed = $this->claim();

        return ['claimed' => $claimed, 'ms' => (hrtime(true) - $started) / 1_000_000];
    }

    /**
     * Asks an endpoint's circuit breaker for permission, once.
     *
     * @return array{probe: bool, token: string|null, defer: int|null, reason: string|null}
     */
    public function probe(): array
    {
        $endpoint = $this->options['endpoint'] ?? '';
        $decision = $this->app->make(CircuitBreaker::class)->acquire($this->tenant(), new EndpointId(is_string($endpoint) ? $endpoint : ''));

        return [
            'probe' => $decision->probeToken !== null,
            'token' => $decision->probeToken,
            'defer' => $decision->deferSeconds,
            'reason' => $decision->reason?->value,
        ];
    }

    /**
     * A real worker that stops when there is nothing left.
     *
     * @return array{processed: int, results: array<string, int>, sent: list<string>}
     */
    public function work(): array
    {
        $transport = $this->transport();
        $certificates = $this->options['http'] ?? null;

        if (is_string($certificates)) {
            $this->dieAfterAResponseOverHttp($certificates);
        }

        if (($this->options['die'] ?? null) === 'record') {
            $this->app->instance(AttemptRepository::class, new class implements AttemptRepository
            {
                public function record(TenantContext $tenant, AttemptRecord $attempt): void
                {
                    posix_kill((int) getmypid(), SIGKILL);
                }

                public function history(TenantContext $tenant, DeliveryId $delivery): array
                {
                    return [];
                }
            });
        }

        $summary = $this->app->make(OutboxWorker::class)->run(
            new WorkerOptions(batch: $this->integer('batch', 10), memoryMb: 1024, stopWhenEmpty: true, recoveryIntervalSeconds: 0),
            new StopSignal,
        );

        return [
            'processed' => $summary->processed,
            'results' => $summary->results,
            'sent' => array_map(static fn (TransportRequest $r): string => $r->headers['webhook-delivery-id'], $transport->requests()),
        ];
    }

    /**
     * A worker for the chaos run: it serves until it is told to stop (SIGTERM) or killed, and the
     * endpoint answers at random. Each send is written to "sent-<pid>" before the answer is given,
     * so what the receiver saw is known even when this process is killed a moment later.
     *
     * @return array{processed: int, results: array<string, int>}
     */
    public function chaos(): array
    {
        mt_srand($this->integer('seed', 1) + (int) getmypid());
        $log = $this->directory.'/sent-'.getmypid();
        $transport = new FakeTransport;
        $transport->using(function (TransportRequest $request) use ($log): TransportResult {
            $this->pause(mt_rand(0, $this->integer('sendMs', 30)));
            file_put_contents($log, ($request->headers['webhook-delivery-id'] ?? '')."\n", FILE_APPEND);
            $roll = mt_rand(1, 100);

            return match (true) {
                $roll <= 70 => TransportResult::response(200),
                $roll <= 80 => TransportResult::response(503),
                $roll <= 85 => TransportResult::response(500),
                $roll <= 90 => TransportResult::failed(TransportResultKind::Timeout, 50),
                $roll <= 95 => TransportResult::response(429, 5, '1'),
                default => TransportResult::response(400),
            };
        });
        $this->app->instance(TransportDriver::class, $transport);
        $this->app->instance(DnsResolver::class, new StaticDnsResolver);

        return $this->serveUntilStopped();
    }

    /**
     * A worker that sends over real HTTP to a receiver on this machine until it is told to stop (SIGTERM).
     *
     * @return array{processed: int, results: array<string, int>}
     */
    public function httpServe(): array
    {
        $this->app->instance(TransportDriver::class, new HttpTransportDriver(caBundle: null));
        $this->app->instance(DestinationGuard::class, new LoopbackGuard);

        return $this->serveUntilStopped();
    }

    /**
     * @return array{processed: int, results: array<string, int>}
     */
    private function serveUntilStopped(): array
    {
        $stop = new StopSignal;
        $stop->listen();

        $summary = $this->app->make(OutboxWorker::class)->run(
            new WorkerOptions(batch: $this->integer('batch', 5), sleepMinMs: 20, sleepMaxMs: 200, memoryMb: 1024, recoveryIntervalSeconds: 2),
            $stop,
        );

        return ['processed' => $summary->processed, 'results' => $summary->results];
    }

    /**
     * Half of a deadlock: locks one endpoint row, says so, and when told to carries on asks for the
     * row the test holds.
     *
     * @return array{result: string}
     */
    public function deadlockPartner(): array
    {
        $first = $this->options['first'] ?? '';
        $second = $this->options['second'] ?? '';
        $this->database->beginTransaction();
        $this->database->table('webhook_endpoints')->where('id', $first)->lockForUpdate()->first();
        touch($this->directory.'/locked');
        $this->waitFor('go-on');

        try {
            $this->database->table('webhook_endpoints')->where('id', $second)->lockForUpdate()->first();
            $result = 'locked';
        } catch (QueryException) {
            $result = 'deadlock';
        }

        $this->database->rollBack();

        return ['result' => $result];
    }

    /**
     * Records messages, each in its own transaction, until told to stop (SIGTERM).
     *
     * @return array{recorded: int}
     */
    public function soakRecord(): array
    {
        mt_srand($this->integer('seed', 1) + (int) getmypid());
        $stop = new StopSignal;
        $stop->listen();
        $messaging = $this->app->make(MessagingManager::class);
        $recorded = 0;

        while (! $stop->requested()) {
            $messaging->transaction(static function () use ($messaging, &$recorded): void {
                $messaging->record(new SampleEvent(aggregateId: (string) mt_rand(), idempotencyKey: bin2hex(random_bytes(12))));
                $recorded++;
            });
            // About what the workers can deliver, so the backlog stays small enough to drain.
            $this->pause(mt_rand(40, 120));
        }

        return ['recorded' => $recorded];
    }

    /**
     * Recovers leases over and over, and makes some of them expire early, as a scheduler that is
     * too eager and workers that are too slow would.
     *
     * @return array{recovered: int}
     */
    public function soakRecover(): array
    {
        mt_srand($this->integer('seed', 1) + (int) getmypid());
        $stop = new StopSignal;
        $stop->listen();
        $recovery = $this->app->make(LeaseRecovery::class);
        $recovered = 0;

        while (! $stop->requested()) {
            $some = $this->database->table('outbox_deliveries')->where('status', 'in_flight')->limit(3)->pluck('id')->all();

            if ($some !== [] && mt_rand(1, 3) === 1) {
                $this->database->table('outbox_deliveries')->whereIn('id', $some)->where('status', 'in_flight')->update(['lease_expires_at' => '2000-01-01 00:00:00']);
            }

            $counts = $recovery->recover($this->tenant(), new RecoveryRequest(100));
            $recovered += array_sum(array_map(array_sum(...), $counts->byTenant()));
            $this->pause(mt_rand(20, 150));
        }

        return ['recovered' => $recovered];
    }

    /**
     * Replays dead letters over and over.
     *
     * @return array{replayed: int}
     */
    public function soakReplay(): array
    {
        $stop = new StopSignal;
        $stop->listen();
        $manager = $this->app->make(DeadLetterManager::class);
        $replayed = 0;

        while (! $stop->requested()) {
            $result = $manager->replayOutbound($this->tenant(), new DeadLetterFilter, 'process-'.getmypid(), 'soak', 3, 0, 50);
            $replayed += count($result->replayed);
            $this->pause(mt_rand(50, 300));
        }

        return ['replayed' => $replayed];
    }

    /** Sends for real, and dies with the answer in hand and nothing written. */
    private function dieAfterAResponseOverHttp(string $certificateAuthority): void
    {
        $this->app->instance(DestinationGuard::class, new LoopbackGuard);
        $this->app->instance(TransportDriver::class, new class(new HttpTransportDriver(caBundle: $certificateAuthority)) implements TransportDriver
        {
            public function __construct(private readonly TransportDriver $http) {}

            public function name(): string
            {
                return $this->http->name();
            }

            public function send(TransportRequest $request): TransportResult
            {
                $result = $this->http->send($request);

                if ($result->successful()) {
                    posix_kill((int) getmypid(), SIGKILL);
                }

                return $result;
            }
        });
    }

    /**
     * The outbox:work command, which runs until it is signalled.
     *
     * @return array{exit: int, output: string}
     */
    public function command(): array
    {
        $this->transport();
        $kernel = $this->app->make(Kernel::class);
        $exit = $kernel->call('outbox:work', ['--batch' => (string) $this->integer('batch', 10), '--memory' => '1024']);

        return ['exit' => $exit, 'output' => $kernel->output()];
    }

    /**
     * Keeps expiring leases under a working worker's feet and recovering them,
     * until every delivery has had its attempt.
     *
     * @return array{recovered: int}
     */
    public function recoverLoop(): array
    {
        $recovery = $this->app->make(LeaseRecovery::class);
        $recovered = 0;
        $deadline = microtime(true) + 45;

        while ($this->database->table('outbox_deliveries')->where('attempt_count', 0)->orWhere('status', 'in_flight')->exists()) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('Deliveries were never all attempted.');
            }

            $started = $this->database->table('outbox_deliveries')
                ->where('status', 'in_flight')->whereNotNull('attempt_started_at')->limit(3)->pluck('id')->all();
            $this->database->table('outbox_deliveries')
                ->whereIn('id', $started)->where('status', 'in_flight')->update(['lease_expires_at' => '2000-01-01 00:00:00']);

            $counts = $recovery->recover($this->tenant(), new RecoveryRequest(100));
            $recovered += array_sum(array_map(array_sum(...), $counts->byTenant()));
            usleep(2000);
        }

        return ['recovered' => $recovered];
    }

    /**
     * Replays every dead letter.
     *
     * @return array{replayed: list<string>}
     */
    public function replay(): array
    {
        $die = $this->integer('dieAtAudit', 0);

        if ($die > 0) {
            $this->app->instance(AuditLog::class, new class($this->app->make(AuditLog::class), $die) implements AuditLog
            {
                private int $written = 0;

                public function __construct(private readonly AuditLog $log, private readonly int $dieAt) {}

                public function record(TenantContext $tenant, AuditEntry $entry): void
                {
                    if (++$this->written === $this->dieAt) {
                        posix_kill((int) getmypid(), SIGKILL);
                    }

                    $this->log->record($tenant, $entry);
                }
            });
        }

        $result = $this->app->make(DeadLetterManager::class)
            ->replayOutbound($this->tenant(), new DeadLetterFilter, 'process-'.getmypid(), 'race');

        return ['replayed' => array_map(static fn (DeliveryId $id): string => $id->value, $result->replayed)];
    }

    /**
     * The outbox:prune command.
     *
     * @return array{exit: int}
     */
    public function prune(): array
    {
        $die = $this->integer('dieAtDelete', 0);
        $chunks = 0;

        $this->app->make(Dispatcher::class)->listen(QueryExecuted::class, function (QueryExecuted $query) use ($die, &$chunks): void {
            if (preg_match('/\Adelete from .outbox_deliveries./i', $query->sql) === 1 && ++$chunks === $die) {
                posix_kill((int) getmypid(), SIGKILL);
            }
        });

        return ['exit' => $this->app->make(Kernel::class)->call('outbox:prune', [
            '--chunk' => (string) $this->integer('chunk', 1000),
            '--sleep-ms' => '0',
        ])];
    }

    private function transport(): FakeTransport
    {
        $transport = new FakeTransport;
        $first = true;

        $transport->using(function () use (&$first): ?TransportResult {
            if (($this->options['die'] ?? null) === 'send') {
                posix_kill((int) getmypid(), SIGKILL);
            }

            if ($first) {
                $first = false;
                touch($this->directory.'/sending');

                if (($this->options['hold'] ?? false) === true) {
                    $this->waitFor('release');
                }
            }

            $ms = $this->integer('sendMs', 0);
            $this->pause(($this->options['jitter'] ?? false) === true ? random_int(0, $ms) : $ms);
            $status = $this->integer('status', 0);

            return $status === 0 ? null : TransportResult::response($status);
        });

        $this->app->instance(TransportDriver::class, $transport);
        $this->app->instance(DnsResolver::class, new StaticDnsResolver);

        return $transport;
    }

    /** A signal cuts a sleep short, so sleep until the time is up. */
    private function pause(int $milliseconds): void
    {
        $until = microtime(true) + $milliseconds / 1000;

        while (($left = $until - microtime(true)) > 0) {
            usleep((int) ($left * 1_000_000));
        }
    }

    private function waitFor(string $file): void
    {
        $deadline = microtime(true) + 45;

        while (! file_exists($this->directory.'/'.$file)) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException("The {$file} signal never came.");
            }

            usleep(5000);
            clearstatcache();
        }
    }

    /**
     * @return list<string>
     */
    private function claim(): array
    {
        $tenant = $this->tenant();
        $batch = $this->app->make(ClaimStrategyFactory::class)->for($tenant)->claim(
            $tenant,
            ClaimTarget::Deliveries,
            new ClaimRequest($this->integer('batch', 10), 60, 'process-'.getmypid()),
        );

        return array_map(static fn (LeasedDelivery $delivery): string => $delivery->id->value, $batch->deliveries);
    }

    private function tenant(): TenantContext
    {
        return new TenantContext(TenantContext::DEFAULT_TENANT, 'lrm');
    }

    private function integer(string $name, int $default): int
    {
        $value = $this->options[$name] ?? $default;

        return is_int($value) ? $value : $default;
    }
}
