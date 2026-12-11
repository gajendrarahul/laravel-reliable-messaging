<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TenantContextTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function validIds(): array
    {
        return [
            'default' => ['default'],
            'every allowed character' => ['Az09._:-'],
            '64 characters' => [str_repeat('a', 64)],
        ];
    }

    #[DataProvider('validIds')]
    public function test_it_accepts_a_valid_tenant_id(string $id): void
    {
        self::assertSame($id, (new TenantContext($id, 'pgsql'))->tenantId);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIds(): array
    {
        return [
            'empty' => [''],
            '65 characters' => [str_repeat('a', 65)],
            'space' => ['a b'],
            'trailing newline' => ["tenant\n"],
            'non-ASCII' => ['ténant'],
            'quote' => ["a'b"],
        ];
    }

    #[DataProvider('invalidIds')]
    public function test_it_rejects_an_invalid_tenant_id(string $id): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TenantContext($id, 'pgsql');
    }

    public function test_it_requires_a_connection_name(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TenantContext('default', '');
    }
}
