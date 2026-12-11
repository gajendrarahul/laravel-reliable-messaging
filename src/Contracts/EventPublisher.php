<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

/**
 * Publishes lifecycle events after commit. A failing listener must not make
 * publish() throw.
 *
 * @internal
 */
interface EventPublisher
{
    public function publish(object $event): void;
}
