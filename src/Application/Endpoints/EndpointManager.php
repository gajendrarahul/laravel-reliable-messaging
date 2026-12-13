<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Endpoints;

use Gajendrarahul\ReliableMessaging\Application\Recording\RecordingConnection;
use Gajendrarahul\ReliableMessaging\Application\SettlementEvents;
use Gajendrarahul\ReliableMessaging\Contracts\AuditLog;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Contracts\EndpointRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Contracts\SecretGenerator;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Audit\AuditEntry;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CancelledDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\CreatedEndpoint;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointChanges;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointView;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\RotatedSecret;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidEndpointConfiguration as Invalid;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;
use Gajendrarahul\ReliableMessaging\Events\Endpoint\EndpointChanged;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryCancelled;

/**
 * Manages webhook endpoints. Every change runs in its own transaction, writes an
 * audit entry in it, and announces itself after it commits. Do not call it
 * inside your own database transaction.
 *
 * $actor says who made the change, for the audit log, for example "user:42".
 */
final class EndpointManager
{
    private const MAX_OVERLAP_SECONDS = 31_536_000;

    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly RecordingConnection $connections,
        private readonly EndpointRepository $endpoints,
        private readonly DeliveryRepository $deliveries,
        private readonly MessageRepository $messages,
        private readonly AuditLog $audit,
        private readonly EndpointPolicy $policy,
        private readonly DestinationGuard $guard,
        private readonly SecretCipher $cipher,
        private readonly SecretGenerator $secrets,
        private readonly IdGenerator $ids,
        private readonly Clock $clock,
        private readonly int $defaultOverlapSeconds,
    ) {}

    /**
     * @throws Invalid
     */
    public function create(TenantContext $tenant, EndpointDefinition $definition, string $actor): CreatedEndpoint
    {
        $tenant = $this->onItsConnection($tenant);
        $this->requireText('actor', $actor, 191);
        $this->policy->validate($definition);
        $this->checkDestination($definition);

        $secret = $definition->secret ?? $this->secrets->generate();
        $encrypted = $this->cipher->encrypt($secret);
        $id = new EndpointId($this->ids->uuid7());

        $view = $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $id, $definition, $encrypted, $actor): EndpointView {
            $this->endpoints->insert($tenant, $id, $definition, $encrypted);
            $view = $this->require($this->endpoints->find($tenant, $id));
            $this->note($tenant, $events, $view, 'created', 'endpoint.created', $actor, context: [
                'name' => $view->name,
                'url' => $view->url,
                'event_types' => $view->eventTypes,
            ]);

            return $view;
        });

        return new CreatedEndpoint($view, $secret);
    }

    /**
     * @throws Invalid
     */
    public function update(TenantContext $tenant, EndpointId $id, EndpointChanges $changes, string $actor): EndpointView
    {
        $tenant = $this->onItsConnection($tenant);
        $this->requireText('actor', $actor, 191);

        // Looking up a name takes as long as a name server likes, so it is done before the
        // transaction holds the row. The check at send time is the one that protects.
        if (array_intersect(['url', 'allowInsecureHttp'], $changes->fields()) !== []) {
            $existing = $this->endpoints->find($tenant, $id);

            if ($existing !== null) {
                $this->checkDestination($changes->applyTo($existing->definition()));
            }
        }

        return $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $id, $changes, $actor): EndpointView {
            $current = $this->lockActive($tenant, $id)->definition();
            $updated = $changes->applyTo($current);
            $this->policy->validate($updated);

            $this->endpoints->update($tenant, $id, $updated);
            $view = $this->require($this->endpoints->find($tenant, $id));
            $this->note($tenant, $events, $view, 'updated', 'endpoint.updated', $actor, context: [
                'previous' => array_intersect_key(get_object_vars($current), array_flip($changes->fields())),
            ]);

            return $view;
        });
    }

    /**
     * @throws Invalid
     */
    public function enable(TenantContext $tenant, EndpointId $id, string $actor): EndpointView
    {
        return $this->setEnabled($tenant, $id, true, $actor);
    }

    /**
     * Messages are still planned for a disabled endpoint. Their deliveries wait.
     *
     * @throws Invalid
     */
    public function disable(TenantContext $tenant, EndpointId $id, string $actor): EndpointView
    {
        return $this->setEnabled($tenant, $id, false, $actor);
    }

    /**
     * Removes the endpoint for good and cancels its pending deliveries.
     *
     * @throws Invalid
     */
    public function archive(TenantContext $tenant, EndpointId $id, string $actor, string $reason): void
    {
        $tenant = $this->onItsConnection($tenant);
        $this->requireText('actor', $actor, 191);
        $this->requireText('reason', $reason, 1000);

        $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $id, $actor, $reason): void {
            $this->lockActive($tenant, $id);
            $this->endpoints->archive($tenant, $id);
            $cancelled = $this->deliveries->cancelPendingForEndpoint($tenant, $id);

            // In id order, so two archives sharing messages cannot deadlock.
            $messages = [];
            foreach ($cancelled as $delivery) {
                $messages[$delivery->messageId->value] = $delivery->messageId;
            }
            ksort($messages, SORT_STRING);

            foreach ($cancelled as $delivery) {
                $events->raise($this->cancelledEvent($tenant, $id, $delivery, $actor));
            }

            foreach ($messages as $message) {
                SettlementEvents::raise($events, $tenant->tenantId, $message, $this->messages->settle($tenant, $message), $this->clock->now());
            }

            $view = $this->require($this->endpoints->find($tenant, $id));
            $this->note($tenant, $events, $view, 'archived', 'endpoint.archived', $actor, $reason, [
                'cancelled_deliveries' => count($cancelled),
            ]);
        });
    }

    /**
     * Replaces the signing secret. The old one stays valid for $overlapSeconds
     * (null = security.secret_rotation_overlap_seconds), so the receiver can
     * switch without losing messages.
     *
     * @param  string|null  $newSecret  your own "whsec_..." value, or null to generate one
     *
     * @throws Invalid
     * @throws InvalidSecret
     */
    public function rotateSecret(
        TenantContext $tenant,
        EndpointId $id,
        string $actor,
        ?int $overlapSeconds = null,
        #[\SensitiveParameter] ?string $newSecret = null,
    ): RotatedSecret {
        $tenant = $this->onItsConnection($tenant);
        $this->requireText('actor', $actor, 191);
        $overlap = $overlapSeconds ?? $this->defaultOverlapSeconds;

        if ($overlap < 0 || $overlap > self::MAX_OVERLAP_SECONDS) {
            throw Invalid::field('overlapSeconds', 'must be between 0 and '.self::MAX_OVERLAP_SECONDS.'.');
        }

        $secret = $newSecret === null ? $this->secrets->generate() : new SigningSecret($newSecret);
        $encrypted = $this->cipher->encrypt($secret);

        $view = $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $id, $encrypted, $overlap, $actor): EndpointView {
            $this->lockActive($tenant, $id);
            $this->endpoints->replaceSecret($tenant, $id, $encrypted, $overlap);
            $view = $this->require($this->endpoints->find($tenant, $id));
            $this->note($tenant, $events, $view, 'secret_rotated', 'endpoint.secret_rotated', $actor, context: [
                'secret_version' => $view->secretVersion,
                'overlap_seconds' => $overlap,
            ]);

            return $view;
        });

        return new RotatedSecret($secret, $view->secretVersion, $view->previousSecretExpiresAt);
    }

    /**
     * Early feedback: the URL goes through the same checks as a request does. A name that does
     * not resolve now is accepted, since it may later.
     *
     * @throws Invalid
     */
    private function checkDestination(EndpointDefinition $definition): void
    {
        $reason = match ($this->guard->check($definition->url, $definition->allowInsecureHttp)) {
            FailureCode::InvalidUrl => 'is not a URL that can be read the same way everywhere; see docs/security/ssrf-protection.md.',
            FailureCode::InsecureScheme => 'must use https. Plain http needs security.allow_insecure_http and the endpoint\'s own flag.',
            FailureCode::SsrfBlockedPort => 'uses a port that is not in security.allowed_ports.',
            FailureCode::SsrfBlockedIp => 'goes to an internal address, which LRM never sends to. Allow the range in security.allowed_cidrs if it is meant.',
            default => null,
        };

        if ($reason !== null) {
            throw Invalid::field('url', $reason);
        }
    }

    public function find(TenantContext $tenant, EndpointId $id): ?EndpointView
    {
        return $this->endpoints->find($this->onItsConnection($tenant), $id);
    }

    /**
     * @return list<EndpointView>
     */
    public function list(TenantContext $tenant, bool $includeArchived = false): array
    {
        return $this->endpoints->all($this->onItsConnection($tenant), $includeArchived);
    }

    private function setEnabled(TenantContext $tenant, EndpointId $id, bool $enabled, string $actor): EndpointView
    {
        $tenant = $this->onItsConnection($tenant);
        $this->requireText('actor', $actor, 191);

        return $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $id, $enabled, $actor): EndpointView {
            $current = $this->lockActive($tenant, $id);
            $this->endpoints->update($tenant, $id, new EndpointDefinition(
                $current->name,
                $current->url,
                $current->eventTypes,
                $current->timeoutSeconds,
                $current->connectTimeoutSeconds,
                $current->maxAttempts,
                $current->allowInsecureHttp,
                $enabled,
            ));
            $view = $this->require($this->endpoints->find($tenant, $id));
            $this->note($tenant, $events, $view, $enabled ? 'enabled' : 'disabled', 'endpoint.updated', $actor, context: [
                'previous' => ['enabled' => $current->enabled],
            ]);

            return $view;
        });
    }

    /** Endpoints live where record() looks for them. */
    private function onItsConnection(TenantContext $tenant): TenantContext
    {
        return new TenantContext($tenant->tenantId, $this->connections->forTenant($tenant));
    }

    private function lockActive(TenantContext $tenant, EndpointId $id): EndpointView
    {
        $view = $this->require($this->endpoints->lock($tenant, $id));

        if ($view->archivedAt !== null) {
            throw Invalid::field('endpointId', 'the endpoint is archived and can no longer change.');
        }

        return $view;
    }

    private function require(?EndpointView $view): EndpointView
    {
        return $view ?? throw Invalid::field('endpointId', 'this tenant has no endpoint with this id.');
    }

    private function requireText(string $field, string $value, int $maxLength): void
    {
        if (trim($value) === '' || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || mb_strlen($value, 'UTF-8') > $maxLength) {
            throw Invalid::field($field, "use 1 to {$maxLength} characters.");
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function note(
        TenantContext $tenant,
        EventBuffer $events,
        EndpointView $view,
        string $change,
        string $action,
        string $actor,
        ?string $reason = null,
        array $context = [],
    ): void {
        $this->audit->record($tenant, new AuditEntry($action, 'endpoint', $view->id->value, $actor, $reason, $context));
        $events->raise(new EndpointChanged(
            $tenant->tenantId,
            $this->clock->now(),
            $view->id->value,
            $change,
            $actor,
            $view->configVersion,
        ));
    }

    private function cancelledEvent(TenantContext $tenant, EndpointId $endpoint, CancelledDelivery $delivery, string $actor): DeliveryCancelled
    {
        return new DeliveryCancelled(
            $tenant->tenantId,
            $this->clock->now(),
            $delivery->messageId->value,
            $delivery->id->value,
            $endpoint->value,
            'endpoint_archived',
            $actor,
        );
    }
}
