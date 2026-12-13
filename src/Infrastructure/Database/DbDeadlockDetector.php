<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database;

use Gajendrarahul\ReliableMessaging\Contracts\DeadlockDetector;
use Illuminate\Database\QueryException;

final class DbDeadlockDetector implements DeadlockDetector
{
    /** 40001: serialization failure (and the SQLSTATE of MySQL's 1213); 40P01: PostgreSQL's deadlock. */
    private const SQLSTATES = ['40001', '40P01'];

    public function isDeadlock(\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                $info = $cause->errorInfo;

                if (in_array((string) ($info[0] ?? ''), self::SQLSTATES, true) || (int) ($info[1] ?? 0) === 1213) {
                    return true;
                }
            }

            if ($cause instanceof \PDOException) {
                $info = $cause->errorInfo;

                if (is_array($info) && (in_array((string) ($info[0] ?? ''), self::SQLSTATES, true) || (int) ($info[1] ?? 0) === 1213)) {
                    return true;
                }
            }
        }

        return false;
    }
}
