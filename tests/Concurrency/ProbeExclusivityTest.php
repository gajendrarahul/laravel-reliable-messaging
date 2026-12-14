<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** Invariant C6: an open circuit lets exactly one probe through, however many ask at once. */
#[RequiresPhpExtension('posix')]
final class ProbeExclusivityTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_sixteen_processes_ask_at_once_and_exactly_one_gets_the_probe(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);

        for ($round = 1; $round <= 3; $round++) {
            $this->openCircuit($db, $endpoint, nextProbeIn: -5);

            $results = WorkerProcesses::run(16, 'probe', $server, json_encode(['endpoint' => $endpoint], JSON_THROW_ON_ERROR));

            $winners = [];
            foreach ($results as $result) {
                self::assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));

                if ($result['probe'] === true) {
                    $winners[] = $result;

                    continue;
                }

                self::assertSame('probe_in_progress', $result['reason'], "round {$round}");
                self::assertGreaterThanOrEqual(5, $result['defer']);
            }

            self::assertCount(1, $winners, "round {$round}: exactly one probe");
            $row = $this->breaker($db, $endpoint);
            self::assertSame(['half_open', $winners[0]['token']], [$row['state'], $row['probe_token']]);
        }
    }

    #[DataProvider('engines')]
    public function test_when_the_probe_has_expired_only_one_of_the_waiting_processes_takes_it_over(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: -5);
        $first = $this->breakerOf()->acquire($this->tenant(), $this->endpointId($endpoint));
        $this->setBreaker($db, $endpoint, ['probe_expires_at' => self::LONG_AGO]);

        $results = WorkerProcesses::run(16, 'probe', $server, json_encode(['endpoint' => $endpoint], JSON_THROW_ON_ERROR));

        $winners = array_values(array_filter($results, static fn (array $r): bool => ($r['probe'] ?? false) === true));
        self::assertCount(1, $winners);
        self::assertNotSame($first->probeToken, $winners[0]['token']);
        self::assertSame($winners[0]['token'], $this->breaker($db, $endpoint)['probe_token']);
    }
}
