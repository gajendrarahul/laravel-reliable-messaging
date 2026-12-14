<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Architecture;

use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxRecorder;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContextStack;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Infrastructure\Observability\StructuredLogger;
use Gajendrarahul\ReliableMessaging\Laravel\MessagingManager;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;
use Illuminate\Container\Container;

/**
 * Octane and queue workers keep singletons for the life of the process. A singleton
 * that holds a tenant, a message or a connection would carry it into the next request.
 * Each one the package registers is reviewed here, and a new one fails this test until
 * somebody has looked at it and added it, with the reason it holds no request state.
 */
final class LongLivedBindingsTest extends TestCase
{
    /** @var array<class-string, string> */
    private const REVIEWED = [
        IdGenerator::class => 'makes ids; holds nothing',
        Clock::class => 'reads the time; holds nothing',
        StructuredLogger::class => 'wraps the log channel; holds only configuration',
        MetricsRecorder::class => 'the guard holds one timestamp for rate-limiting its own warning; the recorder is the host\'s',
        WakeupNotifier::class => 'takes the tenant on each call; holds the Redis connection name',
        TransportDriver::class => 'sends the request it is given; holds configuration',
    ];

    public function test_every_singleton_the_package_registers_has_been_reviewed(): void
    {
        $found = [];
        $scoped = $this->scoped();

        foreach ($this->application()->getBindings() as $abstract => $binding) {
            if (($binding['shared'] ?? false) === true && ! in_array($abstract, $scoped, true) && str_starts_with($abstract, 'Gajendrarahul\\ReliableMessaging\\')) {
                $found[] = $abstract;
            }
        }

        sort($found);
        $reviewed = array_keys(self::REVIEWED);
        sort($reviewed);

        self::assertSame($reviewed, $found, 'a singleton was added or removed: review it for state that belongs to a request');
    }

    public function test_the_things_that_know_a_tenant_are_scoped_so_octane_resets_them(): void
    {
        $property = new \ReflectionProperty(Container::class, 'scopedInstances');
        $scoped = $property->getValue($this->application());
        self::assertIsArray($scoped);

        foreach ([
            TenantContextResolver::class,
            MessageContextStack::class,
            OutboxRecorder::class,
            MessagingManager::class,
        ] as $class) {
            self::assertContains($class, $scoped, "{$class} must be scoped");
        }
    }

    /**
     * @return list<string>
     */
    private function scoped(): array
    {
        $property = new \ReflectionProperty(Container::class, 'scopedInstances');
        $names = $property->getValue($this->application());
        self::assertIsArray($names);

        return array_values(array_filter($names, 'is_string'));
    }
}
