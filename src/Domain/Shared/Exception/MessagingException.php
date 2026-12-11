<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

/**
 * Base class of every LRM exception. Messages contain identifiers only, never
 * secrets, signatures or payloads (docs/api/contracts.md, "Exception hierarchy").
 */
abstract class MessagingException extends \RuntimeException {}
