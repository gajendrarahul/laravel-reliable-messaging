<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;

final readonly class DeliveryReport
{
    public function __construct(
        public DeliveryResult $result,
        public LeasedDelivery $delivery,
        /** null when no attempt was started */
        public ?int $attempt = null,
        public ?int $httpStatus = null,
        public int $durationMs = 0,
        /** true when LRM itself failed while handling the delivery */
        public bool $internalError = false,
    ) {}
}
