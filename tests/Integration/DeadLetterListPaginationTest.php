<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterView;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;
use Gajendrarahul\ReliableMessaging\Tests\Support\DeadLetterTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DeadLetterListPaginationTest extends DeadLetterTestCase
{
    #[DataProvider('engines')]
    public function test_pages_cover_every_dead_letter_once_oldest_first(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $expected = [];

        // Many share a moment, so pages have to break ties by id.
        foreach (['2026-02-01 00:00:03.000001', '2026-02-01 00:00:01', '2026-02-01 00:00:03', '2026-02-01 00:00:02'] as $time) {
            for ($i = 0; $i < 7; $i++) {
                $expected[$this->deadLetter($db, $endpoint, ['dead_lettered_at' => $time])] = $time.(strlen($time) === 19 ? '.000000' : '');
            }
        }

        $this->deadLetter($db, null, ['tenant_id' => 'other']);
        $this->pending($db, 2);
        $ids = array_keys($expected);
        usort($ids, static fn (string $a, string $b): int => [$expected[$a], $a] <=> [$expected[$b], $b]);

        $seen = [];
        $cursor = null;
        $pages = 0;

        do {
            $page = $this->manager()->outbound($this->tenant(), limit: 5, cursor: $cursor);
            array_push($seen, ...array_map(static fn (DeadLetterView $v): string => $v->deliveryId->value, $page->items));
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < 20);

        self::assertSame($ids, $seen);
        self::assertSame(6, $pages);
    }

    #[DataProvider('engines')]
    public function test_each_filter_narrows_the_list(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $erp = $this->insertEndpoint($db, ['name' => 'erp']);
        $crm = $this->insertEndpoint($db, ['name' => 'crm']);
        $first = $this->deadLetter($db, $erp, ['dead_lettered_at' => '2026-02-01 00:00:00']);
        $second = $this->deadLetter(
            $db,
            $crm,
            ['dead_lettered_at' => '2026-02-02 00:00:00', 'last_failure_class' => 'permanent', 'last_failure_code' => 'http_422'],
            ['event_type' => 'invoice.paid', 'aggregate_type' => 'invoice', 'aggregate_id' => '9'],
        );
        $message = new MessageId($this->text($this->delivery($db, $second)['message_id']));
        $day = static fn (int $d): \DateTimeImmutable => new \DateTimeImmutable("2026-02-0{$d} 00:00:00", new \DateTimeZone('UTC'));

        $cases = [
            [new DeadLetterFilter, [$first, $second]],
            [new DeadLetterFilter(endpointId: new EndpointId($erp)), [$first]],
            [new DeadLetterFilter(eventType: 'invoice.paid'), [$second]],
            [new DeadLetterFilter(failureClass: FailureClass::Permanent), [$second]],
            [new DeadLetterFilter(failureCode: 'http_503'), [$first]],
            // "since" includes its moment, "until" does not.
            [new DeadLetterFilter(since: $day(2)), [$second]],
            [new DeadLetterFilter(until: $day(2)), [$first]],
            [new DeadLetterFilter(messageId: $message), [$second]],
            [new DeadLetterFilter(aggregateType: 'invoice', aggregateId: '9'), [$second]],
            [new DeadLetterFilter(endpointId: new EndpointId($erp), eventType: 'invoice.paid'), []],
        ];

        foreach ($cases as [$filter, $expected]) {
            $found = $this->manager()->outbound($this->tenant(), $filter)->items;

            self::assertSame(
                $expected,
                array_map(static fn (DeadLetterView $v): string => $v->deliveryId->value, $found),
                json_encode($filter->toArray(), JSON_THROW_ON_ERROR),
            );
        }
    }

    #[DataProvider('engines')]
    public function test_a_dead_letter_shows_what_went_wrong_but_not_the_payload(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $endpoint = $this->insertEndpoint($db, ['name' => 'erp']);
        [$id] = $this->pending($db, 1, ['max_attempts' => 2], $endpoint);

        foreach ([1, 2] as $ignored) {
            $this->makeDue($db, $id);
            $this->transport->willReturn(TransportResult::response(503, responseExcerpt: 'try later'));
            $this->deliver($this->claimOne());
        }

        $view = Messaging::deadLetters()->outbound($this->tenant())->items[0];

        self::assertSame(
            [$id, 'order.placed', $endpoint, 'erp', 2, 0, FailureClass::Transient, 'http_503', 503, 'try later'],
            [
                $view->deliveryId->value, $view->eventType, $view->endpointId->value, $view->endpointName, $view->attempts,
                $view->replayCount, $view->failureClass, $view->failureCode, $view->httpStatus, $view->responseExcerpt,
            ],
        );
        self::assertObjectNotHasProperty('payload', $view);
        self::assertSame('{}', str_replace(' ', '', $this->manager()->payload($this->tenant(), $view->messageId)));

        $history = $this->manager()->outboundAttempts($this->tenant(), new DeliveryId($id));
        self::assertSame([1, 2], array_column($history, 'attemptNumber'));
        self::assertSame(['http_503', 'http_503'], array_column($history, 'failureCode'));
    }

    #[DataProvider('engines')]
    public function test_another_tenant_sees_nothing(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->deadLetter($db);
        $message = new MessageId($this->text($this->delivery($db, $id)['message_id']));
        $other = $this->tenant('other');

        self::assertSame([], $this->manager()->outbound($other)->items);
        self::assertSame([], $this->manager()->outboundAttempts($other, new DeliveryId($id)));

        $this->expectException(\InvalidArgumentException::class);
        $this->manager()->payload($other, $message);
    }
}
