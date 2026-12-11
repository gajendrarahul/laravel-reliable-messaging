<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan\Fixture\HostApp;

/** Outside the configured package namespace: never checked. */
final class HostCode
{
    public function claim(): string
    {
        return 'SELECT 1 FOR UPDATE';
    }
}
