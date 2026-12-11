<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

final class OutboxTransactionRequired extends RecordingException
{
    public function __construct(string $connection)
    {
        parent::__construct(sprintf(
            'No transaction is open on connection "%s". Record the message inside the same transaction as your '
            .'business writes, for example with Messaging::transaction().',
            $connection,
        ));
    }
}
