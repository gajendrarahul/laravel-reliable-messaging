<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\EffectiveTimeouts;
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;

/** The only I/O outside the database. No transaction is open here. */
final class Send implements Stage
{
    public function __construct(
        private readonly TransportDriver $transport,
        private readonly EffectiveTimeouts $timeouts,
        private readonly int $maxResponseBytes,
        private readonly int $excerptBytes,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        if ($state->refusal !== null) {
            return null;
        }

        $endpoint = $state->endpoint();
        $destination = $state->destination();
        [$connectTimeout, $timeout] = $this->timeouts->for($endpoint);

        $state->result = $this->transport->send(new TransportRequest(
            // The checked URL, not the stored one, so that what was judged is what is requested.
            url: $destination->url,
            pinnedAddresses: $destination->addresses,
            port: $destination->port,
            headers: $state->headers,
            body: $state->body(),
            connectTimeoutSeconds: $connectTimeout,
            timeoutSeconds: $timeout,
            maxResponseBytes: $this->maxResponseBytes,
            excerptBytes: $this->excerptBytes,
            allowInsecureHttp: $destination->allowInsecureHttp,
        ));

        return null;
    }
}
