<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Observability\DatabaseFacts;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * What the health checks ask the database. Every method is read-only, uses an
 * index and has a limit, so a probe stays cheap on any table size.
 *
 * @internal
 */
interface HealthProbe
{
    public const OUTBOX = 'outbox';

    public const INBOX = 'inbox';

    /**
     * @param  int  $timeoutSeconds  the server stops the statement after this long
     *
     * @throws \Throwable when the database cannot be reached
     */
    public function ping(TenantContext $scope, int $timeoutSeconds): void;

    public function facts(TenantContext $scope): DatabaseFacts;

    /**
     * How long the oldest item that is due has been waiting, or null when none is due.
     *
     * @param  self::OUTBOX|self::INBOX  $direction
     * @param  list<string>|null  $tenants
     */
    public function oldestPendingAge(TenantContext $scope, string $direction, ?array $tenants, int $timeoutSeconds): ?int;

    /**
     * Items in flight whose lease ran out more than $graceSeconds ago, counted up to $limit.
     *
     * @param  self::OUTBOX|self::INBOX  $direction
     * @param  list<string>|null  $tenants
     */
    public function expiredLeases(TenantContext $scope, string $direction, ?array $tenants, int $graceSeconds, int $limit, int $timeoutSeconds): int;

    /**
     * @param  self::OUTBOX|self::INBOX  $direction
     * @param  list<string>|null  $tenants
     * @param  int  $limit  counting stops here
     */
    public function deadLetters(TenantContext $scope, string $direction, ?array $tenants, int $limit, int $timeoutSeconds): int;

    /**
     * Age of the oldest pending delivery that was deferred at least once, or null.
     *
     * @param  list<string>|null  $tenants
     */
    public function oldestDeferredAge(TenantContext $scope, ?array $tenants, int $timeoutSeconds): ?int;

    /**
     * Circuits that are not closed, counted up to $limit.
     *
     * @param  list<string>|null  $tenants
     */
    public function openCircuits(TenantContext $scope, ?array $tenants, int $limit, int $timeoutSeconds): int;

    /**
     * Encrypted signing secrets of random endpoints that are not archived.
     *
     * @param  list<string>|null  $tenants
     * @return list<string>
     */
    public function sampleSecrets(TenantContext $scope, ?array $tenants, int $count, int $timeoutSeconds): array;
}
