<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

/** A message could not be recorded. The host transaction should roll back. */
abstract class RecordingException extends MessagingException {}
