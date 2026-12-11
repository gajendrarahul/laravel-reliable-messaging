<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared;

interface IdGenerator
{
    /** Time-ordered, used for primary keys (technology decision D5). */
    public function uuid7(): string;

    /** Random, used where the value must not reveal its creation time. */
    public function uuid4(): string;
}
