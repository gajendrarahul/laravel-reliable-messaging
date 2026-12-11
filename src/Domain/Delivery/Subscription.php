<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;

/** What planning needs to know about an endpoint that is not archived. */
final readonly class Subscription
{
    /**
     * @param  list<string>  $eventTypes
     * @param  int|null  $maxAttempts  null = the configured default
     */
    public function __construct(
        public EndpointId $endpointId,
        public array $eventTypes,
        public ?int $maxAttempts,
        public int $configVersion,
    ) {}
}
