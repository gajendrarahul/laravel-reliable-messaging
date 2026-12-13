<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

use Gajendrarahul\ReliableMessaging\Contracts\DeadlockDetector;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingFailure;
use Gajendrarahul\ReliableMessaging\Domain\Security\Redactor;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidPayload;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\PermanentProcessingFailure;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\ProcessorBrokeTransaction;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/**
 * Turns what a processor threw into what the inbox stores (docs/api/inbox-api.md, "Errors raised by processors").
 */
final class ProcessorOutcomeClassifier
{
    public const PERMANENT = 'processor_permanent';

    public const DEADLOCK = 'db_deadlock';

    public const EXCEPTION = 'processor_exception';

    public const INVALID_PAYLOAD = 'invalid_payload';

    public const TRANSACTION_LEAK = 'transaction_leak';

    private const MAX_MESSAGE_BYTES = 1000;

    public function __construct(
        private readonly DeadlockDetector $deadlocks,
        private readonly Redactor $redactor,
    ) {}

    public function classify(\Throwable $e): ProcessingFailure
    {
        // A stored payload that is not JSON can never be read, however often it is tried.
        $permanent = $e instanceof PermanentProcessingFailure || $e instanceof InvalidPayload;

        return match (true) {
            // Not the message's fault, and the same run would break the transaction again.
            $e instanceof ProcessorBrokeTransaction => new ProcessingFailure(FailureClass::Configuration, self::TRANSACTION_LEAK, $this->describe($e)),
            $permanent => new ProcessingFailure(FailureClass::Permanent, $e instanceof InvalidPayload ? self::INVALID_PAYLOAD : self::PERMANENT, $this->describe($e)),
            $this->deadlocks->isDeadlock($e) => new ProcessingFailure(FailureClass::Transient, self::DEADLOCK, $this->describe($e)),
            default => new ProcessingFailure(FailureClass::Transient, self::EXCEPTION, $this->describe($e)),
        };
    }

    /** The class and the message, redacted. The trace is never stored: it can hold arguments. */
    private function describe(\Throwable $e): string
    {
        return $this->redactor->redact($e::class.': '.$e->getMessage(), self::MAX_MESSAGE_BYTES);
    }
}
