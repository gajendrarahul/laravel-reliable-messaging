<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support\Inbox;

use Gajendrarahul\ReliableMessaging\Contracts\InboxProcessor;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingContext;

/** A processor whose behaviour a test sets. Reset it between tests with {@see self::reset()}. */
final class ScriptedProcessor implements InboxProcessor
{
    /** @var (\Closure(InboxMessage, ProcessingContext): void)|null */
    public static ?\Closure $behaviour = null;

    /** @var list<array{InboxMessage, ProcessingContext}> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$behaviour = null;
        self::$calls = [];
    }

    public function process(InboxMessage $message, ProcessingContext $context): void
    {
        self::$calls[] = [$message, $context];

        if (self::$behaviour !== null) {
            (self::$behaviour)($message, $context);
        }
    }
}
