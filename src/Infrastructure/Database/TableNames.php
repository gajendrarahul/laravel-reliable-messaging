<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;

/**
 * The only source of table, index and constraint identifiers (ADR-012).
 * The prefix is validated because identifiers cannot be bound as parameters.
 * Names exclude the Laravel connection prefix, which the query builder adds.
 */
final readonly class TableNames
{
    /** Keeps the longest prefixed constraint name within PostgreSQL's 63 characters. */
    public const MAX_PREFIX_LENGTH = 20;

    public function __construct(
        public string $prefix = '',
    ) {
        if (preg_match('/\A[A-Za-z0-9_]{0,'.self::MAX_PREFIX_LENGTH.'}\z/', $prefix) !== 1) {
            throw InvalidConfiguration::forKey(
                'database.table_prefix',
                'use at most '.self::MAX_PREFIX_LENGTH.' characters from A-Z a-z 0-9 _',
            );
        }
    }

    public function messages(): string
    {
        return $this->prefix.'outbox_messages';
    }

    public function endpoints(): string
    {
        return $this->prefix.'webhook_endpoints';
    }

    public function deliveries(): string
    {
        return $this->prefix.'outbox_deliveries';
    }

    public function attempts(): string
    {
        return $this->prefix.'outbox_attempts';
    }

    public function inboxMessages(): string
    {
        return $this->prefix.'inbox_messages';
    }

    public function inboxAttempts(): string
    {
        return $this->prefix.'inbox_attempts';
    }

    public function circuitBreakers(): string
    {
        return $this->prefix.'outbox_circuit_breakers';
    }

    public function auditLog(): string
    {
        return $this->prefix.'messaging_audit_log';
    }

    /**
     * @return list<string> all tables, parents before children
     */
    public function all(): array
    {
        return [
            $this->endpoints(),
            $this->circuitBreakers(),
            $this->messages(),
            $this->deliveries(),
            $this->attempts(),
            $this->inboxMessages(),
            $this->inboxAttempts(),
            $this->auditLog(),
        ];
    }

    /** A prefixed index or constraint name. */
    public function index(string $name): string
    {
        return $this->prefix.$name;
    }
}
