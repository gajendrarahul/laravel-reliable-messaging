<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\DeadLetter;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/** One attempt in a delivery's history. */
final readonly class AttemptView
{
    public function __construct(
        public int $attemptNumber,
        public AttemptOutcome $outcome,
        public ?FailureClass $failureClass,
        public ?string $failureCode,
        public ?int $httpStatus,
        public ?int $durationMs,
        public ?int $retryAfterSeconds,
        public ?string $errorMessage,
        public ?string $responseExcerpt,
        public string $workerId,
        public \DateTimeImmutable $attemptedAt,
    ) {}
}
