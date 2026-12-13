<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** Where an inbound message's idempotency key comes from. */
enum IdempotencyStrategy: string
{
    /** A request header, usually the sender's message id. */
    case Header = 'header';

    /** A value in the JSON body, such as "id" or "data.object.id". */
    case PayloadPath = 'payload_path';

    /**
     * The SHA-256 of the body. Two legitimate messages with the same body become one,
     * so a source has to ask for it by name (OD-07).
     */
    case BodyHash = 'body_hash';
}
