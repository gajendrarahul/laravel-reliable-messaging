<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\AttemptRepository;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

final class DbAttemptRepository implements AttemptRepository
{
    private const MAX_ERROR_MESSAGE = 1000;

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly TableNames $tables,
        private readonly IdGenerator $ids,
    ) {}

    public function record(TenantContext $tenant, AttemptRecord $attempt): void
    {
        $connection = $this->connection($tenant);
        $attempts = $connection->getTablePrefix().$this->tables->attempts();
        $deliveries = $connection->getTablePrefix().$this->tables->deliveries();

        $values = [
            'id' => $this->ids->uuid7(),
            'tenant_id' => $tenant->tenantId,
            'delivery_id' => $attempt->deliveryId->value,
            'attempt_number' => $attempt->attemptNumber,
            'outcome' => $attempt->outcome->value,
            'failure_class' => $attempt->failureClass?->value,
            'failure_code' => $attempt->failureCode,
            'http_status' => $attempt->httpStatus,
            'duration_ms' => $attempt->durationMs,
            'retry_after_seconds' => $attempt->retryAfterSeconds,
            'response_excerpt' => $attempt->responseExcerpt,
            'error_message' => $attempt->errorMessage === null ? null : mb_substr($attempt->errorMessage, 0, self::MAX_ERROR_MESSAGE, 'UTF-8'),
            'worker_id' => $attempt->workerId,
            'endpoint_config_version' => $attempt->endpointConfigVersion,
            'secret_version' => $attempt->secretVersion,
        ];

        // started_at and next_available_at come from the delivery as it now stands.
        $connection->insert(
            "INSERT INTO {$attempts} (".implode(', ', array_keys($values)).', started_at, next_available_at)'
                .' VALUES ('.implode(', ', array_fill(0, count($values), '?'))
                .", (SELECT attempt_started_at FROM {$deliveries} WHERE id = ?)"
                .", (SELECT available_at FROM {$deliveries} WHERE id = ? AND status = 'pending'))",
            [...array_values($values), $attempt->deliveryId->value, $attempt->deliveryId->value],
        );
    }

    private function connection(TenantContext $tenant): Connection
    {
        $connection = $this->connections->connection($tenant->connectionName);

        if (! $connection instanceof Connection) {
            throw new \LogicException('LRM needs an Illuminate\\Database\\Connection.');
        }

        return $connection;
    }
}
