<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\DeadLetter;

use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;

/**
 * Which dead letters to look at. Everything given must match; a filter with
 * nothing set matches all of the tenant's dead letters.
 */
final readonly class DeadLetterFilter
{
    /** When the delivery was dead-lettered: from this moment on. */
    public ?\DateTimeImmutable $since;

    /** When the delivery was dead-lettered: before this moment. */
    public ?\DateTimeImmutable $until;

    public function __construct(
        public ?EndpointId $endpointId = null,
        public ?string $eventType = null,
        public ?FailureClass $failureClass = null,
        public ?string $failureCode = null,
        ?\DateTimeInterface $since = null,
        ?\DateTimeInterface $until = null,
        public ?MessageId $messageId = null,
        public ?string $aggregateType = null,
        public ?string $aggregateId = null,
    ) {
        foreach (['eventType' => $eventType, 'failureCode' => $failureCode, 'aggregateType' => $aggregateType, 'aggregateId' => $aggregateId] as $name => $value) {
            if ($value === '' || ($value !== null && strlen($value) > 191)) {
                throw new \InvalidArgumentException("{$name} must be between 1 and 191 characters.");
            }
        }

        if (($aggregateType === null) !== ($aggregateId === null)) {
            throw new \InvalidArgumentException('aggregateType and aggregateId are used together.');
        }

        $this->since = $since === null ? null : \DateTimeImmutable::createFromInterface($since);
        $this->until = $until === null ? null : \DateTimeImmutable::createFromInterface($until);

        if ($this->since !== null && $this->until !== null && $this->since >= $this->until) {
            throw new \InvalidArgumentException('since must be earlier than until.');
        }
    }

    /**
     * The conditions that are set, in a form fit for the audit log.
     *
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return array_filter([
            'endpoint_id' => $this->endpointId?->value,
            'event_type' => $this->eventType,
            'failure_class' => $this->failureClass?->value,
            'failure_code' => $this->failureCode,
            'since' => $this->since?->format(\DateTimeInterface::RFC3339_EXTENDED),
            'until' => $this->until?->format(\DateTimeInterface::RFC3339_EXTENDED),
            'message_id' => $this->messageId?->value,
            'aggregate_type' => $this->aggregateType,
            'aggregate_id' => $this->aggregateId,
        ], static fn (?string $value): bool => $value !== null);
    }
}
