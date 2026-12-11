<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Contracts\MessageSerializer;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;

/**
 * The body and headers of the request. The body is the same bytes on every
 * attempt; only the timestamp and attempt number change.
 */
final class BuildRequest implements Stage
{
    public function __construct(
        private readonly MessageSerializer $serializer,
        private readonly Clock $clock,
        private readonly string $userAgent,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        $message = $state->message();
        $state->body = $this->serializer->envelope($message);
        $state->timestamp = $this->clock->now()->getTimestamp();
        $state->headers = [
            'Content-Type' => 'application/json',
            'User-Agent' => $this->userAgent,
            'webhook-id' => $message->id->value,
            'webhook-timestamp' => (string) $state->timestamp,
            'webhook-delivery-id' => $state->delivery->id->value,
            'webhook-attempt' => (string) $state->attempt(),
            'webhook-event-type' => $message->eventType,
        ];

        return null;
    }
}
