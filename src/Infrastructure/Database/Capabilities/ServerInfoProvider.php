<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities;

use Illuminate\Database\Connection;

/** Seam so tests can inject version strings and server settings. */
interface ServerInfoProvider
{
    public function inspect(Connection $connection): ServerInfo;
}
