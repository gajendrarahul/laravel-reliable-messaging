<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** A header name (in lower case) or a dotted path into the JSON body. */
final readonly class ValueLocation
{
    public function __construct(
        public ValueFrom $from,
        public string $where,
    ) {}
}
