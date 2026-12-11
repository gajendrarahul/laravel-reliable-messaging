<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use PHPUnit\Framework\TestCase;

final class RecordOptionsTest extends TestCase
{
    public function test_nothing_is_overridden_by_default(): void
    {
        $options = new RecordOptions;

        self::assertNull($options->tenant);
        self::assertNull($options->connection);
        self::assertNull($options->correlationId);
        self::assertNull($options->causationId);
        self::assertNull($options->metadata);
    }

    public function test_each_method_returns_a_copy_that_keeps_earlier_choices(): void
    {
        $tenant = new TenantContext('acme', 'tenant');
        $empty = new RecordOptions;

        $options = $empty->forTenant($tenant)
            ->onConnection('reporting')
            ->withCorrelationId('correlation')
            ->withCausationId('causation')
            ->withMetadata(['source' => 'import']);

        self::assertSame($tenant, $options->tenant);
        self::assertSame('reporting', $options->connection);
        self::assertSame('correlation', $options->correlationId);
        self::assertSame('causation', $options->causationId);
        self::assertSame(['source' => 'import'], $options->metadata);
        self::assertNull($empty->tenant);
    }

    public function test_an_id_too_long_for_its_column_is_rejected(): void
    {
        $this->expectException(InvalidOutboxableEvent::class);

        (new RecordOptions)->withCorrelationId(str_repeat('a', 101));
    }
}
