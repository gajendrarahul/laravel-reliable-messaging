<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

/**
 * Tells a deadlock or a serialization failure from any other error. Both are the
 * database asking for the work to be tried again.
 *
 * @internal
 */
interface DeadlockDetector
{
    public function isDeadlock(\Throwable $e): bool;
}
