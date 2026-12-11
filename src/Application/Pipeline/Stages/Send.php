<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\EffectiveTimeouts;
use Gajendrarahul\ReliableMessaging\Contracts\MessageSerializer;
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;

/** The only I/O outside the database. No transaction is open here. */
final class Send implements Stage
{
    public function __construct(
        private readonly TransportDriver $transport,
        private readonly MessageSerializer $serializer,
        private readonly EffectiveTimeouts $timeouts,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        $message = $state->message();
        $endpoint = $state->endpoint();
        [$connectTimeout, $timeout] = $this->timeouts->for($endpoint);

        $state->result = $this->transport->send(new TransportRequest(
            url: $endpoint->url,
            headers: [
                'Content-Type' => 'application/json',
                'webhook-id' => $message->id->value,
                'webhook-delivery-id' => $state->delivery->id->value,
                'webhook-attempt' => (string) $state->attempt(),
                'webhook-event-type' => $message->eventType,
            ],
            body: $this->serializer->envelope($message),
            connectTimeoutSeconds: $connectTimeout,
            timeoutSeconds: $timeout,
        ));

        return null;
    }
}
