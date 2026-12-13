<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\InboundSecretProvider;
use Gajendrarahul\ReliableMessaging\Contracts\InboundSignatureVerifier;
use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxKeys;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\IngestResult;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\NewInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\VerificationResult;
use Gajendrarahul\ReliableMessaging\Domain\Security\RedactionRules;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxDuplicateReceived;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageReceived;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxRequestRejected;
use Psr\Log\LoggerInterface;

/**
 * Receives one webhook: checks it, stores it, and says so only after the commit
 * (docs/api/inbox-api.md, "Incoming webhook lifecycle").
 *
 * The order matters. Nothing reads the body before the sender is verified, apart
 * from its size; nothing is stored that was not verified; the tenant comes from
 * routing data only; and the answer is sent after the commit, never before.
 */
final class InboxIngestor
{
    /**
     * @param  array<string, SourceDefinition>  $sources
     * @param  \Closure(SourceDefinition): InboundSignatureVerifier  $verifiers
     * @param  (\Closure(IngestResult): void)|null  $afterCommit  a seam for tests of a crash between the commit and the answer
     */
    public function __construct(
        private readonly array $sources,
        private readonly int $maxBodyBytes,
        private readonly TenantContextResolver $tenants,
        private readonly InboundSecretProvider $secrets,
        private readonly \Closure $verifiers,
        private readonly TransactionRunner $transactions,
        private readonly InboxRepository $inbox,
        private readonly IdGenerator $ids,
        private readonly EventPublisher $events,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $afterCommit = null,
    ) {}

    public function receive(string $sourceName, InboundRequest $request): InboxResponse
    {
        if (strlen($request->body) > $this->maxBodyBytes) {
            return $this->rejected(null, $sourceName, 'payload_too_large', InboxResponse::payloadTooLarge(), 413);
        }

        if (! $this->isJsonContentType($request->headers['content-type'] ?? '')) {
            return $this->rejected(null, $sourceName, 'unsupported_media_type', InboxResponse::unsupportedMediaType(), 415);
        }

        $source = $this->sources[$sourceName] ?? null;

        if ($source === null) {
            return $this->rejected(null, $sourceName, 'unknown_source', InboxResponse::notFound(), 404);
        }

        // Routing data only: the body is not read yet, and it is never a source of the tenant.
        $tenant = $this->tenants->forInboundRequest($request, $source);

        if ($tenant === null) {
            return $this->rejected(null, $sourceName, 'unknown_tenant', InboxResponse::notFound(), 404);
        }

        $verified = $this->verify($source, $tenant, $request);

        if ($verified === null || ! $verified->isVerified()) {
            $reason = $verified === null ? 'verifier_error' : (string) $verified->reason?->value;
            $this->logger->warning('messaging.inbox.rejected', ['tenant_id' => $tenant->tenantId, 'source' => $source->name, 'reason' => $reason]);

            return $this->rejected($tenant->tenantId, $source->name, 'unauthorized', InboxResponse::unauthorized(), 401);
        }

        // From here on the sender is known, so the body may be read.
        $payload = $this->decode($request->body);

        if ($payload === null) {
            return $this->rejected($tenant->tenantId, $source->name, 'invalid_payload', InboxResponse::invalidPayload(), 400);
        }

        $key = InboxKeys::idempotencyKey($source, $request, $payload);

        if ($key === null) {
            return $this->rejected($tenant->tenantId, $source->name, 'missing_idempotency_key', InboxResponse::missingIdempotencyKey(), 400);
        }

        $message = new NewInboxMessage(
            $this->ids->uuid7(),
            $source->name,
            $verified->externalId,
            $key,
            InboxKeys::eventType($source, $request, $payload),
            $request->body,
            hash('sha256', $request->body),
            RedactionRules::allowedHeaders($request->headers, $source->storeHeaders),
            $this->verifierFor($source)->method(),
            $verified->signedAt,
            $source->maxAttempts,
            $this->ids->uuid7(),
        );

        try {
            $result = $this->transactions->run($tenant, fn (): IngestResult => $this->inbox->ingest($tenant, $message));
        } catch (\Throwable $e) {
            // Nothing was acknowledged, so the sender sends it again.
            $this->logger->error('messaging.inbox.store_failed', ['tenant_id' => $tenant->tenantId, 'source' => $source->name, 'exception' => $e::class]);

            return InboxResponse::unavailable();
        }

        if (! $result instanceof IngestResult) {
            throw new \LogicException('The ingest transaction returned something unexpected.');
        }

        if ($this->afterCommit !== null) {
            ($this->afterCommit)($result);
        }

        return $this->stored($tenant, $source, $message, $result);
    }

    private function stored(TenantContext $tenant, SourceDefinition $source, NewInboxMessage $message, IngestResult $result): InboxResponse
    {
        $now = $this->clock->now();

        if ($result->inserted) {
            $this->publish(new InboxMessageReceived($tenant->tenantId, $message->correlationId, $now, $result->id, $source->name, $message->eventType));

            return InboxResponse::accepted($result->id);
        }

        if (! $result->payloadMatches) {
            // The same key with another body: a sender bug, or a change that will not be processed.
            $this->logger->warning('messaging.inbox.duplicate_payload_mismatch', ['tenant_id' => $tenant->tenantId, 'source' => $source->name, 'inbox_message_id' => $result->id]);
        }

        $this->publish(new InboxDuplicateReceived($tenant->tenantId, null, $now, $result->id, $source->name, $result->duplicateCount, $result->payloadMatches));

        return InboxResponse::duplicate($result->id);
    }

    private function verify(SourceDefinition $source, TenantContext $tenant, InboundRequest $request): ?VerificationResult
    {
        try {
            return $this->verifierFor($source)->verify($request, $source, $this->secrets->secretsFor($source, $tenant));
        } catch (\Throwable $e) {
            // A verifier must not throw; if one does, nothing gets through and the log says why.
            $this->logger->error('messaging.inbox.verifier_failed', ['source' => $source->name, 'exception' => $e::class]);

            return null;
        }
    }

    private function verifierFor(SourceDefinition $source): InboundSignatureVerifier
    {
        return ($this->verifiers)($source);
    }

    private function isJsonContentType(string $header): bool
    {
        $type = strtolower(trim(explode(';', $header, 2)[0]));

        return $type === 'application/json';
    }

    /**
     * @return array<array-key, mixed>|null the body as an array, or null when it is not a JSON object in UTF-8
     */
    private function decode(string $body): ?array
    {
        if (! mb_check_encoding($body, 'UTF-8')) {
            return null;
        }

        try {
            $object = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! $object instanceof \stdClass) {
            return null;
        }

        $array = json_decode($body, true, 512);

        return is_array($array) ? $array : null;
    }

    private function rejected(?string $tenantId, string $source, string $reason, InboxResponse $response, int $status): InboxResponse
    {
        $this->publish(new InboxRequestRejected($tenantId, $this->clock->now(), $source, $reason, $status));

        return $response;
    }

    /** A listener's failure must not change the answer to the sender: the message is already stored. */
    private function publish(object $event): void
    {
        try {
            $this->events->publish($event);
        } catch (\Throwable $e) {
            $this->logger->error('messaging.inbox.event_failed', ['event' => $event::class, 'exception' => $e::class]);
        }
    }
}
