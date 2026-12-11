<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\LeaseRecovery;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\OutboxWorker;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryCounts;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerSummary;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryPipeline;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimBatch;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Testing\FakeTransport;
use Gajendrarahul\ReliableMessaging\Testing\StaticDnsResolver;
use Illuminate\Database\Connection;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * A migrated database with a fake transport, for tests that claim and deliver.
 * Time is moved by rewriting rows, because LRM compares database time.
 */
abstract class DispatchTestCase extends EndpointTestCase
{
    protected const LONG_AGO = '2000-01-01 00:00:00';

    /** The signing secret of every endpoint these tests insert. */
    protected const SECRET = 'whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    protected FakeTransport $transport;

    protected RecordingEventPublisher $events;

    protected RecordingLogger $logger;

    protected StaticDnsResolver $dns;

    protected function defineEnvironment($app): void
    {
        // Endpoint secrets are encrypted with the application key.
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function dispatchDatabase(string $server): Connection
    {
        $db = $this->recordingDatabase($server);
        $this->useFakes();

        return $db;
    }

    protected function useFakes(): void
    {
        $this->transport = new FakeTransport;
        $this->events = new RecordingEventPublisher;
        $this->logger = new RecordingLogger;
        $this->dns = new StaticDnsResolver;
        $this->application()->instance(DnsResolver::class, $this->dns);
        $this->application()->instance(TransportDriver::class, $this->transport);
        $this->application()->instance(EventPublisher::class, $this->events);
        $this->application()->instance(LoggerInterface::class, $this->logger);
    }

    /**
     * With a secret that can be decrypted, so deliveries to it can be signed.
     *
     * @param  array<string, mixed>  $values
     */
    protected function insertEndpoint(Connection $db, array $values = []): string
    {
        return parent::insertEndpoint($db, $values + [
            'secret_encrypted' => $this->application()->make(SecretCipher::class)->encrypt(new SigningSecret(self::SECRET)),
        ]);
    }

    /**
     * Messages with one pending delivery each, all for one new endpoint, due in
     * the order returned.
     *
     * @param  array<string, mixed>  $delivery  columns of every delivery
     * @return list<string> delivery ids
     */
    protected function pending(Connection $db, int $count = 1, array $delivery = [], ?string $endpoint = null): array
    {
        $tenant = $delivery['tenant_id'] ?? 'default';
        $endpoint ??= $this->insertEndpoint($db, ['tenant_id' => $tenant]);
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $message = $this->insertMessage($db, ['tenant_id' => $tenant]);
            $ids[] = $this->insertDelivery($db, $message, $endpoint, $delivery + [
                'available_at' => sprintf('2026-01-01 00:%02d:%02d', intdiv($i, 60), $i % 60),
            ]);
        }

        return $ids;
    }

    /**
     * Many pending deliveries, inserted quickly.
     *
     * @return list<string> delivery ids
     */
    protected function bulk(Connection $db, int $count, string $endpoint, string $status = 'pending'): array
    {
        $ids = [];

        foreach (array_chunk(range(1, $count), 500) as $chunk) {
            $messages = [];
            $deliveries = [];

            foreach ($chunk as $ignored) {
                $message = Uuid::uuid7()->toString();
                $ids[] = $delivery = Uuid::uuid7()->toString();
                $messages[] = [
                    'id' => $message, 'tenant_id' => 'default', 'producer' => 'app', 'event_type' => 'order.placed',
                    'aggregate_type' => 'order', 'aggregate_id' => '1', 'payload' => '{}',
                    'payload_hash' => str_repeat('a', 64), 'payload_bytes' => 2, 'correlation_id' => 'correlation',
                    'occurred_at' => '2026-01-01 00:00:00',
                ];
                $deliveries[] = [
                    'id' => $delivery, 'tenant_id' => 'default', 'message_id' => $message, 'endpoint_id' => $endpoint,
                    'max_attempts' => 12, 'available_at' => '2026-01-01 00:00:00', 'endpoint_config_version' => 1,
                    'status' => $status,
                ];
            }

            $db->table('outbox_messages')->insert($messages);
            $db->table('outbox_deliveries')->insert($deliveries);
        }

        return $ids;
    }

    /**
     * @param  list<string>|null  $tenants
     * @param  list<string>  $exclude
     */
    protected function claim(int $batch = 10, string $worker = 'worker-a', ?array $tenants = null, array $exclude = []): ClaimBatch
    {
        $scope = $this->tenant();

        return $this->application()->make(ClaimStrategyFactory::class)->for($scope)->claim(
            $scope,
            ClaimTarget::Deliveries,
            new ClaimRequest($batch, 60, $worker, $tenants, $exclude),
        );
    }

    protected function claimOne(): LeasedDelivery
    {
        $batch = $this->claim(1);
        self::assertCount(1, $batch->deliveries);

        return $batch->deliveries[0];
    }

    protected function deliveries(): DeliveryRepository
    {
        return $this->application()->make(DeliveryRepository::class);
    }

    protected function deliver(LeasedDelivery $delivery, string $worker = 'worker-a'): DeliveryReport
    {
        return $this->application()->make(DeliveryPipeline::class)->process($this->tenant($delivery->tenantId), $delivery, $worker);
    }

    protected function recover(?RecoveryRequest $request = null): RecoveryCounts
    {
        return $this->application()->make(LeaseRecovery::class)->recover($this->tenant(), $request ?? new RecoveryRequest(100));
    }

    /** Runs a worker in this process until it has nothing left to do. */
    protected function work(?WorkerOptions $options = null, ?StopSignal $stop = null): WorkerSummary
    {
        // PHPUnit itself uses more than the default memory limit.
        return $this->application()->make(OutboxWorker::class)->run(
            $options ?? new WorkerOptions(memoryMb: 4096, stopWhenEmpty: true),
            $stop ?? new StopSignal,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(Connection $db, string $table, string $id): array
    {
        $row = [];

        foreach ((array) $db->table($table)->where('id', $id)->first() as $column => $value) {
            $row[(string) $column] = $value;
        }

        self::assertNotSame([], $row, "No row {$id} in {$table}.");

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    protected function delivery(Connection $db, string $id): array
    {
        return $this->row($db, 'outbox_deliveries', $id);
    }

    protected function messageStatusOf(Connection $db, string $delivery): mixed
    {
        return $this->row($db, 'outbox_messages', $this->text($this->delivery($db, $delivery)['message_id']))['status'];
    }

    /**
     * @return list<array<string, mixed>> the attempts of a delivery, in order
     */
    protected function attempts(Connection $db, string $delivery): array
    {
        $attempts = [];

        foreach ($db->table('outbox_attempts')->where('delivery_id', $delivery)->orderBy('attempt_number')->get() as $row) {
            $attempt = [];

            foreach ((array) $row as $column => $value) {
                $attempt[(string) $column] = $value;
            }

            $attempts[] = $attempt;
        }

        return $attempts;
    }

    protected function expireLease(Connection $db, string $delivery): void
    {
        $db->table('outbox_deliveries')->where('id', $delivery)->update(['lease_expires_at' => self::LONG_AGO]);
    }

    protected function makeDue(Connection $db, string $delivery): void
    {
        $db->table('outbox_deliveries')->where('id', $delivery)->update(['available_at' => self::LONG_AGO]);
    }

    /** A database timestamp, as seconds. */
    protected function seconds(mixed $timestamp): float
    {
        return (float) (new \DateTimeImmutable($this->text($timestamp), new \DateTimeZone('UTC')))->format('U.u');
    }

    protected function text(mixed $value): string
    {
        self::assertIsScalar($value);

        return (string) $value;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return list<T> the published events of one type
     */
    protected function published(string $class): array
    {
        $found = [];

        foreach ($this->events->published as $event) {
            if ($event instanceof $class) {
                $found[] = $event;
            }
        }

        return $found;
    }
}
