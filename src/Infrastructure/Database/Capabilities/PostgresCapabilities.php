<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;

/** docs/database/postgresql-strategy.md, "Capability detection". */
final class PostgresCapabilities
{
    private const MINIMUM = 90500;

    private const CERTIFIED_FROM = 150000;

    public function evaluate(ServerInfo $info): DatabaseCapabilities
    {
        $number = self::versionNumber($info->version);

        if ($number < self::MINIMUM) {
            throw UnsupportedDatabase::because(sprintf('PostgreSQL 9.5 or newer is required for SKIP LOCKED, found "%s".', $info->version));
        }

        if ($info->readOnly) {
            throw UnsupportedDatabase::because('the PostgreSQL server is a read-only replica. Connect to the primary.');
        }

        if ($info->missingClaimIndexes !== []) {
            throw UnsupportedDatabase::because('missing claim index(es): '.implode(', ', $info->missingClaimIndexes).'. Run the migrations.');
        }

        $certified = $number >= self::CERTIFIED_FROM;
        $warnings = [];

        if (! $certified) {
            $warnings[] = sprintf('uncertified PostgreSQL version "%s"', $info->version);
        }

        if ($info->defaultIsolation !== null && $info->defaultIsolation !== 'read committed') {
            $warnings[] = sprintf('default_transaction_isolation is "%s"; host recording transactions will use it', $info->defaultIsolation);
        }

        return new DatabaseCapabilities('pgsql', $info->version, $certified, $warnings);
    }

    /**
     * Accepts server_version_num ("150004") and display forms ("9.6", "PostgreSQL 14.12").
     */
    public static function versionNumber(string $version): int
    {
        if (preg_match('/\A\d{5,6}\z/', $version) === 1) {
            return (int) $version;
        }

        if (preg_match('/(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $version, $parts) !== 1) {
            return 0;
        }

        $major = (int) $parts[1];
        $minor = (int) ($parts[2] ?? 0);

        // From 10 on, the second number is the patch level.
        return $major >= 10 ? $major * 10000 + $minor : $major * 10000 + $minor * 100 + (int) ($parts[3] ?? 0);
    }
}
