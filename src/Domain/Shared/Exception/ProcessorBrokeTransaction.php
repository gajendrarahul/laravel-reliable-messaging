<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

/**
 * A processor left the processing transaction at another level than it found it:
 * it began a transaction it did not end, or ended the one it was given. The
 * message is dead-lettered, because running it again would do the same.
 */
final class ProcessorBrokeTransaction extends InboxException {}
