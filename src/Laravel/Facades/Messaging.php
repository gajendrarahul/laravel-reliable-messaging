<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Facades;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Endpoints\EndpointManager;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContext;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordedMessage;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Laravel\MessagingManager;
use Gajendrarahul\ReliableMessaging\Testing\MessagingFake;
use Illuminate\Support\Facades\Facade;

/**
 * @method static RecordedMessage record(OutboxableEvent $event, ?RecordOptions $options = null)
 * @method static mixed transaction(callable $callback, ?string $connection = null, int $attempts = 1)
 * @method static mixed withContext(MessageContext $context, callable $callback)
 * @method static MessageContext context()
 * @method static EndpointManager endpoints()
 * @method static DeadLetterManager deadLetters()
 * @method static MessagingFake fake()
 *
 * @see MessagingManager
 */
final class Messaging extends Facade
{
    /**
     * @param  (\Closure(OutboxableEvent, ?RecordOptions): bool)|null  $callback
     */
    public static function assertRecorded(string $event, ?\Closure $callback = null): void
    {
        self::fakeOf()->assertRecorded($event, $callback);
    }

    /**
     * @param  (\Closure(OutboxableEvent, ?RecordOptions): bool)|null  $callback
     */
    public static function assertNotRecorded(string $event, ?\Closure $callback = null): void
    {
        self::fakeOf()->assertNotRecorded($event, $callback);
    }

    /**
     * @param  (\Closure(OutboxableEvent, ?RecordOptions): bool)|null  $callback
     */
    public static function assertRecordedTimes(string $event, int $times, ?\Closure $callback = null): void
    {
        self::fakeOf()->assertRecordedTimes($event, $times, $callback);
    }

    public static function assertNothingRecorded(): void
    {
        self::fakeOf()->assertNothingRecorded();
    }

    private static function fakeOf(): MessagingFake
    {
        $manager = self::getFacadeRoot();

        if (! $manager instanceof MessagingManager) {
            throw new \LogicException('The Messaging facade is not bound to the package.');
        }

        return $manager->faked();
    }

    protected static function getFacadeAccessor(): string
    {
        return MessagingManager::class;
    }
}
