<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Contracts\EndpointRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;

/** Plain reads, no locks. */
final class LoadDeliveryContext implements Stage
{
    public function __construct(
        private readonly MessageRepository $messages,
        private readonly EndpointRepository $endpoints,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        $state->message = $this->messages->find($state->tenant, $state->delivery->messageId)
            ?? throw new \LogicException('The delivery refers to a message that does not exist.');
        $state->endpoint = $this->endpoints->find($state->tenant, $state->delivery->endpointId)
            ?? throw new \LogicException('The delivery refers to an endpoint that does not exist.');

        return null;
    }
}
