<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Contracts\CircuitBreaker;
use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Illuminate\Database\Connection;

/** A migrated database with a fake transport and a real circuit breaker, with no jitter. */
abstract class CircuitTestCase extends DispatchTestCase
{
    protected function circuitDatabase(string $server): Connection
    {
        $db = $this->dispatchDatabase($server);
        $this->application()->instance(RandomSource::class, new FixedRandomSource(false));

        return $db;
    }

    protected function breakerOf(): CircuitBreaker
    {
        return $this->application()->make(CircuitBreaker::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected function breaker(Connection $db, string $endpoint): array
    {
        return (array) $db->table('outbox_circuit_breakers')->where('endpoint_id', $endpoint)->first();
    }

    /**
     * Sends one new delivery to the endpoint and returns what the pipeline reported.
     */
    protected function sendOne(Connection $db, string $endpoint, TransportResult $answer): DeliveryReport
    {
        $this->pending($db, 1, [], $endpoint);
        $this->transport->willReturn($answer);

        return $this->deliver($this->claimOne());
    }

    /** Sends deliveries that all fail with a 503. */
    protected function failTimes(Connection $db, string $endpoint, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->sendOne($db, $endpoint, TransportResult::response(503));
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function setBreaker(Connection $db, string $endpoint, array $values): void
    {
        // Endpoints inserted by the test helpers have no breaker row, unlike those made by EndpointManager.
        if (! $db->table('outbox_circuit_breakers')->where('endpoint_id', $endpoint)->exists()) {
            $db->table('outbox_circuit_breakers')->insert(['endpoint_id' => $endpoint, 'tenant_id' => 'default']);
        }

        $db->table('outbox_circuit_breakers')->where('endpoint_id', $endpoint)->update($values);
    }

    /** An open circuit whose next probe is due in $seconds (negative: it is due now). */
    protected function openCircuit(Connection $db, string $endpoint, int $nextProbeIn = -10, int $trips = 1): void
    {
        $this->setBreaker($db, $endpoint, [
            'state' => 'open',
            'consecutive_failures' => 5,
            'consecutive_trips' => $trips,
            'opened_at' => gmdate('Y-m-d H:i:s', time() - 120),
            'next_probe_at' => gmdate('Y-m-d H:i:s', time() + $nextProbeIn),
            'probe_token' => null,
            'probe_expires_at' => null,
        ]);
    }

    protected function number(mixed $value): int
    {
        return (int) $this->text($value);
    }

    /** Seconds from now until the given database time, rounded. */
    protected function secondsFromNow(mixed $timestamp): int
    {
        return (int) round($this->seconds($timestamp) - $this->seconds(gmdate('Y-m-d H:i:s')));
    }

    /**
     * @return EndpointId the id as an object, for calling the breaker directly
     */
    protected function endpointId(string $id): EndpointId
    {
        return new EndpointId($id);
    }
}
