<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\CapabilityDetector;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CapabilityDetectionTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_a_certified_server_passes_without_warnings(string $server): void
    {
        $db = $this->freshDatabase($server);

        $capabilities = $this->application()->make(CapabilityDetector::class)->detect($db);

        self::assertSame($db->getDriverName(), $capabilities->driver);
        self::assertTrue($capabilities->certified, $capabilities->version);
        self::assertSame([], $capabilities->warnings);
    }
}
