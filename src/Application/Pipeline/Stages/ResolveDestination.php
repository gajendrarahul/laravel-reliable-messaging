<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;

/**
 * Checked on every attempt, because DNS can change at any time: where the
 * request may go, decided just before it goes.
 */
final class ResolveDestination implements Stage
{
    public function __construct(
        private readonly DestinationGuard $guard,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        if ($state->refusal !== null) {
            return null;
        }

        $endpoint = $state->endpoint();
        $checked = $this->guard->check($endpoint->url, $endpoint->allowInsecureHttp);

        if ($checked instanceof FailureCode) {
            $state->refusal = $checked;
        } else {
            $state->destination = $checked;
        }

        return null;
    }
}
