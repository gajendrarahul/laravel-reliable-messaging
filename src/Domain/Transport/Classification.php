<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/** A failure: what kind it is (which decides whether to retry) and why. */
final readonly class Classification
{
    public function __construct(
        public FailureClass $class,
        public FailureCode $code,
    ) {}
}
