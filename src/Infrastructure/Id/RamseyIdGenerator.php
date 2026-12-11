<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Id;

use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Ramsey\Uuid\Uuid;

final class RamseyIdGenerator implements IdGenerator
{
    public function uuid7(): string
    {
        return Uuid::uuid7()->toString();
    }

    public function uuid4(): string
    {
        return Uuid::uuid4()->toString();
    }
}
