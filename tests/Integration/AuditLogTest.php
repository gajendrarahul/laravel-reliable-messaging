<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\AuditLog;
use Gajendrarahul\ReliableMessaging\Domain\Audit\AuditEntry;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class AuditLogTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_an_entry_is_stored_with_its_tenant_and_context(string $server): void
    {
        $db = $this->freshDatabase($server);
        $subject = Uuid::uuid7()->toString();

        $this->application()->make(AuditLog::class)->record(
            new TenantContext('acme', 'lrm'),
            new AuditEntry('endpoint.archived', 'endpoint', $subject, 'user:1', 'churned', ['name' => 'erp']),
        );

        $row = (array) $db->table('messaging_audit_log')->first();
        self::assertSame('acme', $row['tenant_id']);
        self::assertSame('endpoint.archived', $row['action']);
        self::assertSame('endpoint', $row['subject_type']);
        self::assertSame($subject, $row['subject_id']);
        self::assertSame('user:1', $row['actor']);
        self::assertSame('churned', $row['reason']);
        self::assertIsString($row['context']);
        self::assertSame(['name' => 'erp'], json_decode($row['context'], true));
        self::assertNotNull($row['created_at']);
    }

    #[DataProvider('engines')]
    public function test_an_entry_rolls_back_with_its_transaction(string $server): void
    {
        $db = $this->freshDatabase($server);
        $db->beginTransaction();

        $this->application()->make(AuditLog::class)->record(
            new TenantContext('acme', 'lrm'),
            new AuditEntry('endpoint.created', 'endpoint', Uuid::uuid7()->toString(), 'user:1'),
        );
        $db->rollBack();

        self::assertSame(0, $db->table('messaging_audit_log')->count());
    }
}
