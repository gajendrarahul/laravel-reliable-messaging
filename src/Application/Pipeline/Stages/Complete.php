<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\AttemptCompletion;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;

/**
 * Success is a 2xx response. Everything else counts as transient until the HTTP
 * transport brings the full failure catalog.
 */
final class Complete implements Stage
{
    public function __construct(
        private readonly AttemptCompletion $completion,
    ) {}

    public function handle(DeliveryState $state): DeliveryReport
    {
        $result = $state->result();

        return $state->report($result->successful()
            ? $this->completion->succeeded($state)
            : $this->completion->failed($state, FailureClass::Transient, self::code($result)));
    }

    private static function code(TransportResult $result): string
    {
        return $result->httpStatus === null ? $result->kind->value : 'http_'.$result->httpStatus;
    }
}
