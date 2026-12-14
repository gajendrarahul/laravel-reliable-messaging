<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Endpoints\EndpointManager;
use Gajendrarahul\ReliableMessaging\Application\Recording\RecordingConnection;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxRecorder;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContext;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContextStack;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordedMessage;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Testing\FakeOutboxRecorder;
use Gajendrarahul\ReliableMessaging\Testing\MessagingFake;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;

/**
 * The package's entry point, also available as the Messaging facade. It holds
 * no tenant or message state of its own.
 */
final class MessagingManager
{
    private ?MessagingFake $fake = null;

    public function __construct(
        private readonly Application $app,
    ) {}

    /**
     * Stores a message in the transaction that is currently open.
     *
     * @see OutboxRecorder::record() for the exceptions
     */
    public function record(OutboxableEvent $event, ?RecordOptions $options = null): RecordedMessage
    {
        return $this->app->make(OutboxRecorder::class)->record($event, $options);
    }

    /**
     * Records messages in memory from now on, for tests. The recorder in the
     * container is replaced, so code that takes an OutboxRecorder is covered too.
     */
    public function fake(): MessagingFake
    {
        $recorder = new FakeOutboxRecorder;
        $this->app->instance(OutboxRecorder::class, $recorder);

        return $this->fake = new MessagingFake($recorder);
    }

    /** The fake made by fake(). @throws \LogicException when fake() was not called */
    public function faked(): MessagingFake
    {
        return $this->fake ?? throw new \LogicException('Call Messaging::fake() before asserting.');
    }

    /** Create, change and remove the webhook endpoints messages are delivered to. */
    public function endpoints(): EndpointManager
    {
        return $this->app->make(EndpointManager::class);
    }

    /** Look at deliveries that were given up on, and replay or discard them. */
    public function deadLetters(): DeadLetterManager
    {
        return $this->app->make(DeadLetterManager::class);
    }

    /**
     * Runs $callback in a transaction on the connection record() will use, so
     * business writes and messages commit together.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function transaction(callable $callback, ?string $connection = null, int $attempts = 1): mixed
    {
        $name = $this->app->make(RecordingConnection::class)->current($connection);

        return $this->app->make(DatabaseManager::class)
            ->connection($name)
            ->transaction(static fn () => $callback(), max(1, $attempts));
    }

    /**
     * Messages recorded inside $callback take their correlation and causation ids from $context.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withContext(MessageContext $context, callable $callback): mixed
    {
        return $this->app->make(MessageContextStack::class)->run($context, $callback);
    }

    /** The surrounding context, or a new one with a fresh correlation id. */
    public function context(): MessageContext
    {
        return $this->app->make(MessageContextStack::class)->current()
            ?? new MessageContext($this->app->make(IdGenerator::class)->uuid7());
    }
}
