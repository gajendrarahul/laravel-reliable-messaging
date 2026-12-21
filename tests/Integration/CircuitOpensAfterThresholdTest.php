<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitOpened;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use PHPUnit\Framework\Attributes\DataProvider;

final class CircuitOpensAfterThresholdTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_the_fifth_failure_in_a_row_opens_the_circuit(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);

        $this->failTimes($db, $endpoint, 4);

        $row = $this->breaker($db, $endpoint);
        self::assertSame(['closed', 4], [$row['state'], $this->number($row['consecutive_failures'])]);
        self::assertSame([], $this->published(CircuitOpened::class));

        $this->failTimes($db, $endpoint, 1);

        $row = $this->breaker($db, $endpoint);
        self::assertSame(['open', 5, 1], [$row['state'], $this->number($row['consecutive_failures']), $this->number($row['consecutive_trips'])]);
        self::assertEqualsWithDelta(60, $this->secondsFromNow($row['next_probe_at']), 2);
        self::assertNotNull($row['opened_at']);
        self::assertNull($row['probe_token']);

        $opened = $this->published(CircuitOpened::class);
        self::assertCount(1, $opened);
        self::assertSame([$endpoint, 5, 'default'], [$opened[0]->endpointId, $opened[0]->consecutiveFailures, $opened[0]->tenantId]);
        self::assertEquals(new \DateTimeImmutable($this->text($row['next_probe_at']), new \DateTimeZone('UTC')), $opened[0]->nextProbeAt->setTimezone(new \DateTimeZone('UTC')), 'the event says when the probe is due');
    }

    #[DataProvider('engines')]
    public function test_a_success_in_between_starts_the_count_again(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);

        $this->failTimes($db, $endpoint, 4);
        $this->sendOne($db, $endpoint, TransportResult::response(200));

        $row = $this->breaker($db, $endpoint);
        self::assertSame(['closed', 0], [$row['state'], $this->number($row['consecutive_failures'])]);
        self::assertNotNull($row['last_success_at']);

        $this->failTimes($db, $endpoint, 4);

        self::assertSame('closed', $this->breaker($db, $endpoint)['state']);
    }

    #[DataProvider('engines')]
    public function test_failures_that_say_nothing_about_the_endpoint_do_not_count(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);

        // A permanent 4xx, a refused signature, and a redirect.
        for ($i = 0; $i < 3; $i++) {
            foreach ([422, 401, 302] as $status) {
                $this->sendOne($db, $endpoint, TransportResult::response($status));
            }
        }

        $row = $this->breaker($db, $endpoint);
        self::assertSame(['closed', 0], [$row['state'], $this->number($row['consecutive_failures'])]);
        self::assertNull($row['last_failure_at']);
    }

    #[DataProvider('engines')]
    public function test_the_threshold_comes_from_the_configuration(string $server): void
    {
        config()->set('reliable-messaging.circuit_breaker.failure_threshold', 2);
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);

        $this->failTimes($db, $endpoint, 2);

        self::assertSame('open', $this->breaker($db, $endpoint)['state']);
    }

    #[DataProvider('engines')]
    public function test_a_failure_does_not_open_another_endpoints_circuit(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $broken = $this->insertEndpoint($db, ['name' => 'broken']);
        $fine = $this->insertEndpoint($db, ['name' => 'fine']);

        $this->failTimes($db, $broken, 5);
        $this->sendOne($db, $fine, TransportResult::response(200));

        self::assertSame(['open', 'closed'], [$this->breaker($db, $broken)['state'], $this->breaker($db, $fine)['state']]);
    }

    #[DataProvider('engines')]
    public function test_the_switch_turns_the_breaker_off(string $server): void
    {
        config()->set('reliable-messaging.circuit_breaker.enabled', false);
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);

        $this->failTimes($db, $endpoint, 8);

        self::assertSame(0, $db->table('outbox_circuit_breakers')->count(), 'nothing is read or written');
        self::assertSame(8, $db->table('outbox_attempts')->count());
    }

    #[DataProvider('engines')]
    public function test_a_tenants_breaker_row_is_found_and_opened_in_shared_mode(string $server): void
    {
        config()->set('reliable-messaging.tenancy.mode', 'shared');
        config()->set('reliable-messaging.tenancy.resolvers.context', SwitchingTenantResolver::class);
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db, ['tenant_id' => 'acme']);

        for ($i = 0; $i < 5; $i++) {
            $this->pending($db, 1, ['tenant_id' => 'acme'], $endpoint);
            $this->transport->willReturn(TransportResult::response(503));
            $this->deliver($this->claimOne());
        }

        $rows = $db->table('outbox_circuit_breakers')->get();
        self::assertCount(1, $rows, 'one row, made for the tenant of the endpoint');
        $row = $rows->first();
        self::assertInstanceOf(\stdClass::class, $row);
        self::assertSame(['acme', 'open'], [$row->tenant_id, $row->state]);
        self::assertSame('acme', $this->published(CircuitOpened::class)[0]->tenantId);
    }
}
