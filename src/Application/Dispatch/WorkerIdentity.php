<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

/** "{hostname}:{pid}:{8 random hex}", plus an optional label. At most 150 characters. */
final class WorkerIdentity
{
    public static function generate(?string $name = null): string
    {
        $host = substr((string) preg_replace('/[^A-Za-z0-9._-]/', '-', (string) gethostname()), 0, 80);
        $id = sprintf('%s:%d:%s', $host === '' ? 'unknown' : $host, (int) getmypid(), bin2hex(random_bytes(4)));

        return substr($name === null ? $id : $id.':'.$name, 0, 150);
    }
}
