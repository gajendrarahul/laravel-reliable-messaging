<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/**
 * One row of attempt history. The start time and the next retry time are taken
 * from the delivery, so they are always database time.
 */
final readonly class AttemptRecord
{
    public function __construct(
        public DeliveryId $deliveryId,
        public int $attemptNumber,
        public AttemptOutcome $outcome,
        public string $workerId,
        public int $endpointConfigVersion,
        public ?FailureClass $failureClass = null,
        public ?string $failureCode = null,
        public ?int $httpStatus = null,
        public ?int $durationMs = null,
        /** Must already be free of secrets and payload contents. */
        public ?string $errorMessage = null,
    ) {}
}
