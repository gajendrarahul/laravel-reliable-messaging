<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\CurrentDatabaseName;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\ConnectionIdentityCheck;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\TenantScope;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingLogger;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTenantManager;
use Illuminate\Database\ConnectionResolverInterface;
use PHPUnit\Framework\TestCase;

final class TenantScopeTest extends TestCase
{
    public function test_it_activates_runs_and_deactivates(): void
    {
        $manager = new RecordingTenantManager;

        $result = $this->scope($manager)->run($this->tenant('a'), function (TenantContext $t) use ($manager): string {
            $manager->calls[] = 'work '.$t->tenantId;

            return 'result';
        });

        self::assertSame('result', $result);
        self::assertSame(['activate a', 'work a', 'deactivate a'], $manager->calls);
    }

    public function test_it_deactivates_when_the_work_throws(): void
    {
        $manager = new RecordingTenantManager;
        $failure = new \RuntimeException('work failed');

        self::assertSame($failure, $this->capture(fn () => $this->scope($manager)->run($this->tenant('a'), static fn () => throw $failure)));
        self::assertSame(['activate a', 'deactivate a'], $manager->calls);
    }

    public function test_it_deactivates_when_activation_throws(): void
    {
        $manager = new RecordingTenantManager;
        $manager->failOnActivate = new \RuntimeException('activate failed');

        self::assertSame($manager->failOnActivate, $this->capture(fn () => $this->scope($manager)->run($this->tenant('a'), static fn (): bool => true)));
        self::assertSame(['activate a', 'deactivate a'], $manager->calls);
    }

    public function test_a_deactivation_error_is_logged_and_does_not_mask_the_original(): void
    {
        $manager = new RecordingTenantManager;
        $manager->failOnDeactivate = new \LogicException('deactivate failed');
        $logger = new RecordingLogger;
        $original = new \RuntimeException('work failed');

        self::assertSame($original, $this->capture(fn () => $this->scope($manager, $logger)->run($this->tenant('a'), static fn () => throw $original)));
        self::assertSame(['error messaging.tenant_deactivation_failed'], $logger->lines);
    }

    public function test_a_deactivation_error_is_thrown_when_nothing_else_failed(): void
    {
        $manager = new RecordingTenantManager;
        $manager->failOnDeactivate = new \LogicException('deactivate failed');

        self::assertSame($manager->failOnDeactivate, $this->capture(fn () => $this->scope($manager)->run($this->tenant('a'), static fn (): bool => true)));
    }

    public function test_it_closes_the_connection_after_each_tenant_by_default(): void
    {
        $purged = new \ArrayObject;
        $scope = $this->scope(new RecordingTenantManager, purged: $purged, maxOpen: 0);

        $scope->run($this->tenant('a'), static fn (): bool => true);
        $this->capture(fn () => $scope->run($this->tenant('b'), static fn () => throw new \RuntimeException));

        self::assertSame(['tenant_a', 'tenant_b'], $purged->getArrayCopy());
    }

    public function test_it_closes_the_least_recently_used_connection_beyond_the_limit(): void
    {
        $purged = new \ArrayObject;
        $scope = $this->scope(new RecordingTenantManager, purged: $purged, maxOpen: 2);

        foreach (['a', 'b', 'a', 'c'] as $id) {
            $scope->run($this->tenant($id), static fn (): bool => true);
        }

        self::assertSame(['tenant_b'], $purged->getArrayCopy());
    }

    /**
     * @param  \ArrayObject<int, mixed>|null  $purged
     */
    private function scope(RecordingTenantManager $manager, ?RecordingLogger $logger = null, ?\ArrayObject $purged = null, int $maxOpen = 0): TenantScope
    {
        $logger ??= new RecordingLogger;
        $identity = new ConnectionIdentityCheck(self::createStub(ConnectionResolverInterface::class), new CurrentDatabaseName, $logger);
        $purge = $purged === null ? null : static function (string $connection) use ($purged): void {
            $purged->append($connection);
        };

        return new TenantScope($manager, $identity, $logger, $purge, $maxOpen);
    }

    private function tenant(string $id): TenantContext
    {
        return new TenantContext($id, 'tenant_'.$id);
    }

    private function capture(\Closure $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }

        self::fail('Expected an exception.');
    }
}
