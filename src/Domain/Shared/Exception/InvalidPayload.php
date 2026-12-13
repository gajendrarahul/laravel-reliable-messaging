<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

/** A stored or received payload that is not what it should be. The message never includes the payload. */
final class InvalidPayload extends InboxException {}
