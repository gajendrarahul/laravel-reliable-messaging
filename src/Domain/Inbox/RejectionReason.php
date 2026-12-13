<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** Why an inbound request was not accepted. It is logged, and never told to the sender. */
enum RejectionReason: string
{
    case MissingHeaders = 'missing_headers';
    case BadSignature = 'bad_signature';
    case TimestampOutOfTolerance = 'timestamp_out_of_tolerance';
    case Malformed = 'malformed';
}
