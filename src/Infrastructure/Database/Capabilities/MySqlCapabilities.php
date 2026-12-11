<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;

/** docs/database/mysql-strategy.md, "Capability detection". */
final class MySqlCapabilities
{
    private const MINIMUM = '8.0.1';

    private const MAX_REASONABLE_LOCK_WAIT = 60;

    public function evaluate(ServerInfo $info): DatabaseCapabilities
    {
        if (stripos($info->version, 'mariadb') !== false) {
            throw UnsupportedDatabase::because(sprintf('MariaDB is not supported, found "%s".', $info->version));
        }

        $number = preg_match('/\A\d+\.\d+(?:\.\d+)?/', $info->version, $match) === 1 ? $match[0] : '0';

        if (version_compare($number, self::MINIMUM, '<')) {
            throw UnsupportedDatabase::because(sprintf('MySQL 8.0.1 or newer is required for SKIP LOCKED, found "%s".', $info->version));
        }

        if ($info->binaryLogEnabled && strcasecmp((string) $info->binlogFormat, 'ROW') !== 0) {
            throw UnsupportedDatabase::because(sprintf('binlog_format must be ROW, found "%s".', $info->binlogFormat));
        }

        if ($info->readOnly) {
            throw UnsupportedDatabase::because('the MySQL server is read-only. Connect to the primary.');
        }

        if ($info->missingClaimIndexes !== []) {
            throw UnsupportedDatabase::because('missing claim index(es): '.implode(', ', $info->missingClaimIndexes).'. Run the migrations.');
        }

        // Certified: 8.4 LTS, and 9.0 or newer.
        $certified = version_compare($number, '9.0', '>=')
            || version_compare($number, '8.4', '>=') && version_compare($number, '8.5', '<');
        $warnings = [];

        if (! $certified) {
            $warnings[] = sprintf('uncertified MySQL version "%s"', $info->version);
        }

        if ($info->lockWaitTimeout !== null && $info->lockWaitTimeout > self::MAX_REASONABLE_LOCK_WAIT) {
            $warnings[] = sprintf('innodb_lock_wait_timeout is %d seconds, above %d', $info->lockWaitTimeout, self::MAX_REASONABLE_LOCK_WAIT);
        }

        return new DatabaseCapabilities('mysql', $info->version, $certified, $warnings);
    }
}
