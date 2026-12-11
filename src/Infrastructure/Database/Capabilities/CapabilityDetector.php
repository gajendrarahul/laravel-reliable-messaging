<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Illuminate\Database\Connection;
use Psr\Log\LoggerInterface;

final class CapabilityDetector
{
    public function __construct(
        private readonly ServerInfoProvider $servers,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @throws UnsupportedDatabase when LRM must not run against this server
     */
    public function detect(Connection $connection): DatabaseCapabilities
    {
        $driver = $connection->getDriverName();

        if ($driver !== 'pgsql' && $driver !== 'mysql') {
            throw UnsupportedDatabase::driver($driver);
        }

        $info = $this->servers->inspect($connection);

        $capabilities = $info->driver === 'pgsql'
            ? (new PostgresCapabilities)->evaluate($info)
            : (new MySqlCapabilities)->evaluate($info);

        foreach ($capabilities->warnings as $warning) {
            $this->logger->warning('messaging.database_warning: '.$warning, ['connection' => $connection->getName()]);
        }

        return $capabilities;
    }
}
