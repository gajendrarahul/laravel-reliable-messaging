<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Status;

final readonly class StatusRequest
{
    public function __construct(
        /** An endpoint id or name. Limits the delivery and circuit figures to it. */
        public ?string $endpoint = null,
        /** Count finished rows exactly, however many there are. */
        public bool $exact = false,
    ) {}
}
