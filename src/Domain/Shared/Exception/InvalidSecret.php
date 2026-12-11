<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

final class InvalidSecret extends SecurityException
{
    public function __construct()
    {
        // The rejected value is never repeated.
        parent::__construct('A signing secret must be "whsec_" followed by base64 of 24 to 64 bytes.');
    }
}
