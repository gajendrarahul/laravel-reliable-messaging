<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

/**
 * Thrown by a processor for a message that can never succeed, such as a payload
 * it cannot understand. The processing transaction is rolled back and the message
 * is dead-lettered at once; retrying would only fail again.
 */
final class PermanentProcessingFailure extends InboxException {}
