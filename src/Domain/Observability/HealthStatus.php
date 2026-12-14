<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

enum HealthStatus: string
{
    case Ok = 'OK';
    case Info = 'INFO';
    case Warning = 'WARNING';
    case Unknown = 'UNKNOWN';
    case Critical = 'CRITICAL';

    /** How bad it is, for choosing the worst of several. */
    public function rank(): int
    {
        return match ($this) {
            self::Ok, self::Info => 0,
            self::Warning => 1,
            self::Unknown => 2,
            self::Critical => 3,
        };
    }

    /** The monitoring convention: 0 OK, 1 WARNING, 2 CRITICAL, 3 UNKNOWN. */
    public function exitCode(): int
    {
        return match ($this) {
            self::Ok, self::Info => 0,
            self::Warning => 1,
            self::Critical => 2,
            self::Unknown => 3,
        };
    }

    /**
     * @param  list<HealthStatus>  $statuses
     */
    public static function worst(array $statuses): self
    {
        $worst = self::Ok;

        foreach ($statuses as $status) {
            if ($status->rank() > $worst->rank()) {
                $worst = $status;
            }
        }

        return $worst;
    }
}
