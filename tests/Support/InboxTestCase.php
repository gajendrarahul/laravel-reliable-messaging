<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxClaimBatch;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\IngestResult;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\LeasedInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\NewInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Ramsey\Uuid\Uuid;

/** A migrated database for tests of the inbox. Time is moved by rewriting rows, because LRM compares database time. */
abstract class InboxTestCase extends IntegrationTestCase
{
    protected const LONG_AGO = '2000-01-01 00:00:00';

    /** A database timestamp, as seconds. */
    protected function seconds(mixed $timestamp): float
    {
        self::assertIsScalar($timestamp);

        return (float) (new \DateTimeImmutable((string) $timestamp, new \DateTimeZone('UTC')))->format('U.u');
    }

    protected function text(mixed $value): string
    {
        self::assertIsScalar($value);

        return (string) $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function decoded(mixed $column): array
    {
        $decoded = json_decode($this->text($column), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    protected function tenant(string $id = 'default'): TenantContext
    {
        return new TenantContext($id, 'lrm');
    }

    protected function inboxDatabase(string $server): Connection
    {
        return $this->freshDatabase($server);
    }

    protected RecordingEventPublisher $events;

    protected function defineEnvironment($app): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function tearDown(): void
    {
        ScriptedProcessor::reset();

        parent::tearDown();
    }

    /**
     * A database with an "orders" table standing in for the host's own data, a source called
     * "stripe" and the {@see ScriptedProcessor} for every event type of it.
     *
     * @param  array<string, mixed>  $settings  inbox settings to add or replace
     */
    protected function processingDatabase(string $server, array $settings = []): Connection
    {
        $db = $this->inboxDatabase($server);
        $db->getSchemaBuilder()->create('orders', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
        });
        $settings += [
            'sources' => ['stripe' => [
                'verifier' => 'standard_webhooks_v1',
                'secrets' => ['whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY='],
                'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id'],
            ]],
            'processors' => ['stripe' => ['*' => ScriptedProcessor::class]],
        ];

        // Only these keys: the others keep the package's defaults.
        foreach ($settings as $key => $value) {
            config()->set('reliable-messaging.inbox.'.$key, $value);
        }

        $this->events = new RecordingEventPublisher;
        $this->application()->instance(EventPublisher::class, $this->events);

        return $db;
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

    protected function inbox(): InboxRepository
    {
        return $this->application()->make(InboxRepository::class);
    }

    /**
     * @param  list<string>|null  $tenants
     */
    protected function claimInbox(int $batch = 10, string $worker = 'worker-a', ?array $tenants = null, int $leaseSeconds = 60): InboxClaimBatch
    {
        $scope = $this->tenant();

        return $this->application()->make(ClaimStrategyFactory::class)->for($scope)->claimInbox(
            $scope,
            new ClaimRequest($batch, $leaseSeconds, $worker, $tenants),
        );
    }

    protected function claimOneInbox(): LeasedInboxMessage
    {
        $batch = $this->claimInbox(1);
        self::assertCount(1, $batch->messages);

        return $batch->messages[0];
    }

    /**
     * A message as the controller would store it.
     *
     * @param  array<string, string>  $headers
     */
    protected function newMessage(string $key = 'evt_1', string $payload = '{"id":"evt_1"}', ?string $eventType = 'invoice.paid', string $source = 'stripe', int $maxAttempts = 5, array $headers = ['content-type' => 'application/json']): NewInboxMessage
    {
        return new NewInboxMessage(
            Uuid::uuid7()->toString(),
            $source,
            $key,
            $key,
            $eventType,
            $payload,
            hash('sha256', $payload),
            $headers,
            'standard_webhooks_v1',
            null,
            $maxAttempts,
            'correlation-1',
        );
    }

    /** Stores a message in its own transaction, as ingest does. */
    protected function ingest(NewInboxMessage $message, string $tenant = 'default'): IngestResult
    {
        $scope = $this->tenant($tenant);

        $result = $this->application()->make(TransactionRunner::class)->run($scope, fn () => $this->inbox()->ingest($scope, $message));
        self::assertInstanceOf(IngestResult::class, $result);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected function inboxRow(Connection $db, string $id): array
    {
        $row = [];

        foreach ((array) $db->table('inbox_messages')->where('id', $id)->first() as $column => $value) {
            $row[(string) $column] = $value;
        }

        self::assertNotSame([], $row, "No row {$id} in inbox_messages.");

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function inboxAttempts(Connection $db, string $id): array
    {
        $attempts = [];

        foreach ($db->table('inbox_attempts')->where('inbox_message_id', $id)->orderBy('attempt_number')->get() as $row) {
            $attempt = [];

            foreach ((array) $row as $column => $value) {
                $attempt[(string) $column] = $value;
            }

            $attempts[] = $attempt;
        }

        return $attempts;
    }
}
