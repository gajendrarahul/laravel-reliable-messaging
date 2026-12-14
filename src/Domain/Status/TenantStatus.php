<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Status;

/** The outbound and inbound backlog of one tenant, as of one moment. */
final readonly class TenantStatus
{
    /**
     * @param  array<string, int>  $deliveries  count by status; finished ones are left out when only estimated
     * @param  array<string, int>  $circuits  endpoints by breaker state
     * @param  list<string>  $unhealthyEndpoints  names of the endpoints whose circuit is open or half-open
     * @param  array<string, int>|null  $messages  null when the figures are limited to one endpoint
     * @param  array<string, int>|null  $inbox  null when the figures are limited to one endpoint
     */
    public function __construct(
        public string $tenantId,
        public array $deliveries,
        /** Seconds the longest-waiting eligible delivery has waited; null when nothing is eligible. */
        public ?int $oldestPendingAgeSeconds,
        public int $inFlight,
        public int $inFlightExpired,
        public int $deadLetters,
        public ?int $oldestDeadLetterAgeSeconds,
        public array $circuits,
        public array $unhealthyEndpoints,
        /** Pending deliveries that have been put off at least once. */
        public int $deferred,
        /** Age of the oldest delivery among them, counted from when it was created. */
        public ?int $oldestDeferredAgeSeconds,
        public ?array $messages,
        public ?array $inbox,
        /** Seconds the longest-waiting eligible inbox message has waited. Only metrics use it, so it is not in the JSON. */
        public ?int $inboxOldestPendingAgeSeconds = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $values = [
            'deliveries' => (object) $this->deliveries,
            'oldest_pending_age_seconds' => $this->oldestPendingAgeSeconds,
            'in_flight' => ['count' => $this->inFlight, 'lease_expired' => $this->inFlightExpired],
            'dead_letters' => ['count' => $this->deadLetters, 'oldest_age_seconds' => $this->oldestDeadLetterAgeSeconds],
            'circuits' => ['by_state' => (object) $this->circuits, 'unhealthy_endpoints' => $this->unhealthyEndpoints],
            'deferred' => ['count' => $this->deferred, 'oldest_age_seconds' => $this->oldestDeferredAgeSeconds],
        ];

        if ($this->messages !== null) {
            $values['messages'] = (object) $this->messages;
        }

        if ($this->inbox !== null) {
            $values['inbox'] = (object) $this->inbox;
        }

        return $values;
    }
}
