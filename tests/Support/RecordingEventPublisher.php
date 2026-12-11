<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;

final class RecordingEventPublisher implements EventPublisher
{
    /** @var list<object> */
    public array $published = [];

    /** @var (\Closure(object): void)|null */
    public ?\Closure $onPublish = null;

    public function publish(object $event): void
    {
        $this->published[] = $event;

        if ($this->onPublish !== null) {
            ($this->onPublish)($event);
        }
    }
}
