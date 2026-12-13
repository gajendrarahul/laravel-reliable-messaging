<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/** How one run of a processor ended. */
enum InboxAttemptOutcome: string
{
    case Processed = 'processed';
    case Skipped = 'skipped';
    case TransientFailure = 'transient_failure';
    case PermanentFailure = 'permanent_failure';
    /** The worker never reported back; recovery wrote this. */
    case Abandoned = 'abandoned';

    public static function failure(FailureClass $class): self
    {
        return $class === FailureClass::Transient ? self::TransientFailure : self::PermanentFailure;
    }
}
