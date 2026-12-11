<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;

/** How a started attempt ends: delivered, scheduled again, or dead-lettered. */
final readonly class CompletionCommand
{
    private function __construct(
        public DeliveryId $deliveryId,
        public LeaseToken $lease,
        public DeliveryStatus $status,
        public ?int $retryDelaySeconds,
        public ?FailureClass $failureClass,
        public ?string $failureCode,
        public ?int $httpStatus,
    ) {}

    public static function delivered(DeliveryId $id, LeaseToken $lease, ?int $httpStatus): self
    {
        return new self($id, $lease, DeliveryStatus::Delivered, null, null, null, $httpStatus);
    }

    public static function retry(DeliveryId $id, LeaseToken $lease, int $delaySeconds, FailureClass $class, string $code, ?int $httpStatus = null): self
    {
        return new self($id, $lease, DeliveryStatus::Pending, max(0, $delaySeconds), $class, $code, $httpStatus);
    }

    public static function deadLetter(DeliveryId $id, LeaseToken $lease, FailureClass $class, string $code, ?int $httpStatus = null): self
    {
        return new self($id, $lease, DeliveryStatus::DeadLettered, null, $class, $code, $httpStatus);
    }
}
