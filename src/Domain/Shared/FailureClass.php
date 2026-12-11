<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared;

/** docs/reliability/failure-handling.md. Only transient failures are retried. */
enum FailureClass: string
{
    case Transient = 'transient';
    case Permanent = 'permanent';
    case Security = 'security';
    case Configuration = 'configuration';
}
