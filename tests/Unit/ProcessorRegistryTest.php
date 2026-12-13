<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Inbox\ProcessorRegistry;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\NoopProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use PHPUnit\Framework\TestCase;

final class ProcessorRegistryTest extends TestCase
{
    private function registry(?\Closure $factory = null): ProcessorRegistry
    {
        return new ProcessorRegistry([
            'stripe' => ['invoice.paid' => NoopProcessor::class, '*' => ScriptedProcessor::class],
            'github' => ['push' => NoopProcessor::class],
        ], $factory ?? static fn (string $class): object => new $class);
    }

    public function test_the_event_type_wins_over_the_fallback(): void
    {
        self::assertSame(NoopProcessor::class, $this->registry()->classFor('stripe', 'invoice.paid'));
    }

    public function test_the_fallback_takes_what_has_no_processor_of_its_own(): void
    {
        self::assertSame(ScriptedProcessor::class, $this->registry()->classFor('stripe', 'charge.failed'));
        self::assertSame(ScriptedProcessor::class, $this->registry()->classFor('stripe', null));
    }

    public function test_without_a_fallback_an_unknown_event_has_no_processor(): void
    {
        self::assertNull($this->registry()->classFor('github', 'issues'));
        self::assertNull($this->registry()->classFor('github', null));
        self::assertNull($this->registry()->classFor('other', 'push'));
    }

    public function test_each_make_is_a_new_instance(): void
    {
        $registry = $this->registry();

        self::assertNotSame($registry->make(NoopProcessor::class), $registry->make(NoopProcessor::class));
    }

    public function test_something_that_is_not_a_processor_is_refused(): void
    {
        $this->expectException(InvalidConfiguration::class);

        $this->registry(static fn (): object => new \stdClass)->make(NoopProcessor::class);
    }
}
