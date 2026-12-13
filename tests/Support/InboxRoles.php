<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxIngestor;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxLeaseRecovery;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxWorker;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Testing\InboxRequestFactory;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\RoleProcessor;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;

/**
 * What a worker.php process does in the inbox tests. The environment variables
 * LRM_INBOX_DIR, LRM_INBOX_DIE and LRM_INBOX_HOLD steer {@see RoleProcessor}. Options:
 *
 * - batch   claim size
 * - body    ingest: the request body
 * - lease   seconds a claim lasts, to let it run out while a processor is still running
 * - id      ingest: the webhook-id header, which is also the idempotency key
 */
final class InboxRoles
{
    public const SECRET = 'whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    /**
     * @param  array<array-key, mixed>  $options
     */
    public function __construct(
        private readonly Application $app,
        string $directory,
        private readonly array $options,
    ) {
        putenv('LRM_INBOX_DIR='.$directory);
        $config = $app->make(Repository::class);
        $config->set('reliable-messaging.inbox.sources', ['stripe' => [
            'verifier' => 'standard_webhooks_v1',
            'secrets' => [self::SECRET],
            'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id'],
        ]]);
        $config->set('reliable-messaging.inbox.processors', ['stripe' => ['*' => RoleProcessor::class]]);

        if (is_int($options['lease'] ?? null)) {
            $config->set('reliable-messaging.inbox.lease_seconds', $options['lease']);
        }
    }

    /**
     * A real worker that stops when there is nothing left.
     *
     * @return array{processed: int, results: array<string, int>}
     */
    public function work(): array
    {
        $summary = $this->app->make(InboxWorker::class)->run(
            new WorkerOptions(batch: $this->integer('batch', 10), memoryMb: 1024, stopWhenEmpty: true, recoveryIntervalSeconds: 0),
            new StopSignal,
        );

        return ['processed' => $summary->processed, 'results' => $summary->results];
    }

    /**
     * One recovery pass.
     *
     * @return array<string, array<string, int>>
     */
    public function recover(): array
    {
        $counts = $this->app->make(InboxLeaseRecovery::class)->recover(
            new TenantContext(TenantContext::DEFAULT_TENANT, 'lrm'),
            new RecoveryRequest(limit: 100, workerId: 'recovery-'.getmypid()),
        );

        return $counts->byTenant();
    }

    /**
     * Receives one signed webhook.
     *
     * @return array{status: int, answer: mixed, id: mixed}
     */
    public function ingest(): array
    {
        $body = is_string($this->options['body'] ?? null) ? $this->options['body'] : '{"order":1}';
        $id = is_string($this->options['id'] ?? null) ? $this->options['id'] : null;
        $signed = InboxRequestFactory::standardWebhooks(self::SECRET)->request($body, $id);
        $response = $this->app->make(InboxIngestor::class)->receive('stripe', $signed->inbound());

        return ['status' => $response->status, 'answer' => $response->body['status'] ?? null, 'id' => $response->body['inbox_message_id'] ?? null];
    }

    private function integer(string $name, int $default): int
    {
        $value = $this->options[$name] ?? $default;

        return is_int($value) ? $value : $default;
    }
}
