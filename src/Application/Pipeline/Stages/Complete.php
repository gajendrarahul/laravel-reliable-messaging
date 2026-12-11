<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\AttemptCompletion;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;

/** Stores the outcome. */
final class Complete implements Stage
{
    public function __construct(
        private readonly AttemptCompletion $completion,
    ) {}

    public function handle(DeliveryState $state): DeliveryReport
    {
        $failure = $state->failure;

        return $state->report($failure === null
            ? $this->completion->succeeded($state)
            : $this->completion->failed($state, $failure->class, $failure->code->value, $state->errorMessage));
    }
}
