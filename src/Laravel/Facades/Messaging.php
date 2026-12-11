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
use Illuminate\Support\Facades\Facade;

/**
 * @method static RecordedMessage record(OutboxableEvent $event, ?RecordOptions $options = null)
 * @method static mixed transaction(callable $callback, ?string $connection = null, int $attempts = 1)
 * @method static mixed withContext(MessageContext $context, callable $callback)
 * @method static MessageContext context()
 * @method static EndpointManager endpoints()
 * @method static DeadLetterManager deadLetters()
 *
 * @see MessagingManager
 */
final class Messaging extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return MessagingManager::class;
    }
}
