<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\AttemptRepository;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\AttemptView;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

final class DbAttemptRepository implements AttemptRepository
{
    use ReadsRows;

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

    public function history(TenantContext $tenant, DeliveryId $delivery): array
    {
        $rows = $this->connection($tenant)->table($this->tables->attempts())
            ->useWritePdo()
            ->where('delivery_id', $delivery->value)
            ->where('tenant_id', $tenant->tenantId)
            ->orderBy('attempt_number')
            ->get()
            ->all();

        return array_values(array_map(function (object $row): AttemptView {
            $row = (array) $row;
            $class = $this->nullableText($row, 'failure_class');

            return new AttemptView(
                $this->integer($row, 'attempt_number'),
                AttemptOutcome::from($this->text($row, 'outcome')),
                $class === null ? null : FailureClass::from($class),
                $this->nullableText($row, 'failure_code'),
                $this->nullableInteger($row, 'http_status'),
                $this->nullableInteger($row, 'duration_ms'),
                $this->nullableInteger($row, 'retry_after_seconds'),
                $this->nullableText($row, 'error_message'),
                $this->nullableText($row, 'response_excerpt'),
                $this->text($row, 'worker_id'),
                $this->time($row, 'attempted_at'),
            );
        }, $rows));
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
