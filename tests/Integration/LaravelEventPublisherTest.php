<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;
use Illuminate\Support\Facades\Event;

final class LaravelEventPublisherTest extends TestCase
{
    public function test_a_throwing_listener_does_not_reach_the_caller(): void
    {
        $seen = new \ArrayObject;
        Event::listen(\stdClass::class, static function () use ($seen): never {
            $seen->append(true);

            throw new \RuntimeException('listener failed');
        });

        $this->application()->make(EventPublisher::class)->publish(new \stdClass);

        self::assertCount(1, $seen);
    }
}
