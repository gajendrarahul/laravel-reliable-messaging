<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProbeLeaseExpiryReacquireTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_a_probe_that_never_reports_back_can_be_taken_over_after_its_lease(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: -5);
        $tenant = $this->tenant();
        $id = $this->endpointId($endpoint);

        $lost = $this->breakerOf()->acquire($tenant, $id);
        self::assertNotNull($lost->probeToken);
        self::assertNotNull($this->breakerOf()->acquire($tenant, $id)->deferSeconds, 'still held');

        $this->setBreaker($db, $endpoint, ['probe_expires_at' => self::LONG_AGO]);
        $taken = $this->breakerOf()->acquire($tenant, $id);

        self::assertNotNull($taken->probeToken);
        self::assertNotSame($lost->probeToken, $taken->probeToken);
        self::assertSame($taken->probeToken, $this->breaker($db, $endpoint)['probe_token']);

        // The first prober finally answers. It no longer holds the probe, so nothing changes.
        $this->db($db, $tenant, fn () => $this->breakerOf()->recordOutcome($tenant, $id, $lost, AttemptOutcome::Delivered));
        $row = $this->breaker($db, $endpoint);
        self::assertSame(['half_open', $taken->probeToken], [$row['state'], $row['probe_token']]);

        // The new holder's answer counts.
        $this->db($db, $tenant, fn () => $this->breakerOf()->recordOutcome($tenant, $id, $taken, AttemptOutcome::Delivered));
        self::assertSame('closed', $this->breaker($db, $endpoint)['state']);
    }

    /**
     * recordOutcome runs inside the caller's transaction.
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function db(Connection $db, mixed $tenant, \Closure $work): mixed
    {
        return $db->transaction($work);
    }
}
