<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Illuminate\Contracts\Events\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * Dispatches through Laravel. A throwing listener is logged and swallowed, so
 * it cannot undo or repeat committed work.
 */
final class LaravelEventPublisher implements EventPublisher
{
    public function __construct(
        private readonly Dispatcher $dispatcher,
        private readonly LoggerInterface $logger,
    ) {}

    public function publish(object $event): void
    {
        try {
            $this->dispatcher->dispatch($event);
        } catch (\Throwable $e) {
            $this->logger->error('messaging.listener_failed', [
                'event' => $event::class,
                'exception' => $e::class,
            ]);
        }
    }
}
