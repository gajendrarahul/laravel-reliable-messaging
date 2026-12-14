<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('posix')]
final class ProbeCrashTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_a_prober_killed_mid_probe_is_replaced_after_its_lease_and_the_circuit_closes(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: -5);
        [$id] = $this->pending($db, 1, [], $endpoint);

        $prober = WorkerProcesses::start(1, 'work', $server, '{"hold":true}');
        $prober->waitForFile('sending');
        $held = $this->breaker($db, $endpoint);
        self::assertSame('half_open', $held['state']);
        self::assertNotNull($held['probe_token']);

        $prober->signal(SIGKILL);
        $prober->results();

        // The circuit stays half-open, and everybody else keeps waiting.
        $waiting = $this->breakerOf()->acquire($this->tenant(), $this->endpointId($endpoint));
        self::assertNull($waiting->probeToken);
        self::assertSame('half_open', $this->breaker($db, $endpoint)['state']);

        // The probe's lease runs out, and so does the delivery's.
        $this->setBreaker($db, $endpoint, ['probe_expires_at' => self::LONG_AGO]);
        $this->expireLease($db, $id);
        $this->recover();
        self::assertSame('abandoned', $this->attempts($db, $id)[0]['outcome']);
        self::assertSame('half_open', $this->breaker($db, $endpoint)['state'], 'an abandoned attempt says nothing about the endpoint');
        self::assertSame(5, $this->number($this->breaker($db, $endpoint)['consecutive_failures']));

        $this->makeDue($db, $id);
        $this->work();

        self::assertSame('delivered', $this->delivery($db, $id)['status']);
        $row = $this->breaker($db, $endpoint);
        self::assertSame(['closed', 0], [$row['state'], $this->number($row['consecutive_trips'])]);
    }
}
