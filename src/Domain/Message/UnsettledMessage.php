<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;

/** A message still pending although nothing is left to send for it. */
final readonly class UnsettledMessage
{
    public function __construct(
        public string $tenantId,
        public MessageId $id,
    ) {}
}
