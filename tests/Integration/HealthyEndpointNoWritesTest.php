<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;

final class HealthyEndpointNoWritesTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_successful_deliveries_never_write_to_the_breaker_table(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->setBreaker($db, $endpoint, ['state' => 'closed']);
        $this->pending($db, 40, [], $endpoint);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(200));

        $statements = [];
        $db->listen(function (QueryExecuted $query) use (&$statements): void {
            if (str_contains($query->sql, 'outbox_circuit_breakers')) {
                $statements[] = strtoupper((string) strtok(ltrim($query->sql), " \n")).(str_contains($query->sql, 'FOR UPDATE') ? ' FOR UPDATE' : '');
            }
        });

        $this->work();

        self::assertSame(40, $db->table('outbox_deliveries')->where('status', 'delivered')->count());
        self::assertSame(40, count($statements));
        self::assertSame(['SELECT' => 40], array_count_values($statements), 'one read each, and no UPDATE, INSERT or locking read');
        self::assertSame(0, $this->number($this->breaker($db, $endpoint)['consecutive_failures']));
    }

    #[DataProvider('engines')]
    public function test_the_first_success_after_failures_writes_once_and_then_it_is_quiet_again(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->failTimes($db, $endpoint, 3);
        self::assertSame(3, $this->number($this->breaker($db, $endpoint)['consecutive_failures']));

        $this->sendOne($db, $endpoint, TransportResult::response(200));
        self::assertSame(0, $this->number($this->breaker($db, $endpoint)['consecutive_failures']));

        $statements = [];
        $db->listen(function (QueryExecuted $query) use (&$statements): void {
            if (str_contains($query->sql, 'outbox_circuit_breakers') && ! str_starts_with(strtoupper(ltrim($query->sql)), 'SELECT')) {
                $statements[] = $query->sql;
            }
        });
        $this->sendOne($db, $endpoint, TransportResult::response(200));

        self::assertSame([], $statements);
    }
}
