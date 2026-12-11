<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\DeadLetter;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;

/**
 * One dead letter, for lists and screens. It deliberately has no payload; ask
 * DeadLetterManager::payload() when you really need it.
 */
final readonly class DeadLetterView
{
    /**
     * @param  string|null  $errorMessage  from the last attempt, already redacted
     * @param  string|null  $responseExcerpt  from the last attempt, already redacted
     */
    public function __construct(
        public DeliveryId $deliveryId,
        public MessageId $messageId,
        public string $eventType,
        public EndpointId $endpointId,
        public string $endpointName,
        public int $attempts,
        public int $replayCount,
        public ?FailureClass $failureClass,
        public ?string $failureCode,
        public ?int $httpStatus,
        public ?string $errorMessage,
        public ?string $responseExcerpt,
        public \DateTimeImmutable $deadLetteredAt,
    ) {}
}
