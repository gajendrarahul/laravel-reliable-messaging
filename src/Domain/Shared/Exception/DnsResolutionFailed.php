<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

/** The name server did not answer. "No such name" is an empty answer, not this. */
final class DnsResolutionFailed extends MessagingException
{
    public function __construct()
    {
        parent::__construct('A host name could not be resolved right now.');
    }
}
