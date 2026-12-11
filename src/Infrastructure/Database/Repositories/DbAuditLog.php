<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\AuditLog;
use Gajendrarahul\ReliableMessaging\Domain\Audit\AuditEntry;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\ConnectionResolverInterface;

final class DbAuditLog implements AuditLog
{
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly TableNames $tables,
        private readonly IdGenerator $ids,
    ) {}

    public function record(TenantContext $tenant, AuditEntry $entry): void
    {
        $this->connections->connection($tenant->connectionName)->table($this->tables->auditLog())->insert([
            'id' => $this->ids->uuid7(),
            'tenant_id' => $tenant->tenantId,
            'action' => $entry->action,
            'subject_type' => $entry->subjectType,
            'subject_id' => $entry->subjectId,
            'actor' => $entry->actor,
            'reason' => $entry->reason,
            'context' => $entry->context === null ? null : json_encode($entry->context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
