<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Inbox\ProcessorOutcomeClassifier;
use Gajendrarahul\ReliableMessaging\Contracts\DeadlockDetector;
use Gajendrarahul\ReliableMessaging\Domain\Security\Redactor;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidPayload;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\PermanentProcessingFailure;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\ProcessorBrokeTransaction;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProcessorOutcomeClassifierTest extends TestCase
{
    private function classifier(bool $deadlock = false): ProcessorOutcomeClassifier
    {
        return new ProcessorOutcomeClassifier(new class($deadlock) implements DeadlockDetector
        {
            public function __construct(private readonly bool $deadlock) {}

            public function isDeadlock(\Throwable $e): bool
            {
                return $this->deadlock;
            }
        }, new Redactor);
    }

    /**
     * @return iterable<string, array{\Throwable, bool, FailureClass, string}>
     */
    public static function cases(): iterable
    {
        yield 'permanent' => [new PermanentProcessingFailure('no such customer'), false, FailureClass::Permanent, 'processor_permanent'];
        yield 'invalid payload' => [new InvalidPayload('not JSON'), false, FailureClass::Permanent, 'invalid_payload'];
        yield 'broke the transaction' => [new ProcessorBrokeTransaction('left it open'), false, FailureClass::Configuration, 'transaction_leak'];
        yield 'deadlock' => [new \RuntimeException('deadlock found'), true, FailureClass::Transient, 'db_deadlock'];
        yield 'anything else' => [new \RuntimeException('boom'), false, FailureClass::Transient, 'processor_exception'];
        yield 'a type error is a bug, and retried' => [new \TypeError('bad'), false, FailureClass::Transient, 'processor_exception'];
    }

    #[DataProvider('cases')]
    public function test_each_kind_of_failure_gets_its_class_and_code(\Throwable $e, bool $deadlock, FailureClass $class, string $code): void
    {
        $failure = $this->classifier($deadlock)->classify($e);

        self::assertSame($class, $failure->class);
        self::assertSame($code, $failure->code);
    }

    public function test_the_stored_text_names_the_class_and_is_redacted_and_bounded(): void
    {
        $e = new \RuntimeException('failed with Authorization: Bearer abc.def.ghi and '.str_repeat('x', 5000));

        $message = $this->classifier()->classify($e)->message;

        self::assertStringStartsWith(\RuntimeException::class.': ', $message);
        self::assertStringNotContainsString('abc.def.ghi', $message);
        self::assertLessThanOrEqual(1000, strlen($message));
    }
}
