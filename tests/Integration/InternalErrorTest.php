<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Contracts\EndpointRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageSerializer;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A bug in LRM, or in something it calls, must not loop for ever or kill the worker. */
final class InternalErrorTest extends DispatchTestCase
{
    private const LEAK = 'whsec_do-not-store-me';

    #[DataProvider('engines')]
    public function test_an_exception_while_sending_is_a_failed_attempt_and_the_worker_goes_on(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$broken, $fine] = $this->pending($db, 2);
        $this->transport->using(static fn (TransportRequest $request): null => $request->headers['webhook-delivery-id'] === $broken
            ? throw new \RuntimeException('failed with '.self::LEAK)
            : null);

        $summary = $this->work();

        self::assertSame('empty', $summary->reason);
        $row = $this->delivery($db, $broken);
        self::assertSame(['pending', 'internal_error'], [$row['status'], $row['last_failure_code']]);
        $attempt = $this->attempts($db, $broken)[0];
        self::assertSame(\RuntimeException::class, $attempt['error_message']);
        self::assertStringNotContainsString(self::LEAK, json_encode($attempt, JSON_THROW_ON_ERROR));
        self::assertSame('delivered', $this->delivery($db, $fine)['status']);
        self::assertContains('error messaging.internal_error', $this->logger->lines);
    }

    #[DataProvider('engines')]
    public function test_an_exception_before_the_attempt_begins_still_uses_an_attempt(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db, 1, ['max_attempts' => 2]);
        $this->breakLoading();

        $this->work();
        self::assertEquals(1, $this->delivery($db, $id)['attempt_count']);
        self::assertSame('pending', $this->delivery($db, $id)['status']);

        $this->makeDue($db, $id);
        $this->work();

        self::assertSame('dead_lettered', $this->delivery($db, $id)['status']);
        self::assertCount(2, $this->attempts($db, $id));
        self::assertSame('dead_lettered', $this->messageStatusOf($db, $id));
        self::assertSame([], $this->transport->requests());
    }

    #[DataProvider('engines')]
    public function test_an_exception_while_building_the_request_is_counted_and_nothing_is_sent(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db, 1, ['max_attempts' => 2]);
        $serializer = $this->createStub(MessageSerializer::class);
        $serializer->method('envelope')->willThrowException(new \RuntimeException('boom'));
        $this->application()->instance(MessageSerializer::class, $serializer);

        $this->work();
        $this->makeDue($db, $id);
        $this->work();

        self::assertSame('dead_lettered', $this->delivery($db, $id)['status']);
        self::assertSame(['internal_error', 'internal_error'], array_column($this->attempts($db, $id), 'failure_code'));
        self::assertSame([], $this->transport->requests());
    }

    /** Enough of them in a row means the process itself may be broken. */
    #[DataProvider('engines')]
    public function test_too_many_in_a_row_stop_the_worker_and_release_the_rest(string $server): void
    {
        config()->set('reliable-messaging.delivery.max_consecutive_internal_errors', 2);
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 6);
        $this->breakLoading();

        $summary = $this->work(new WorkerOptions(batch: 6, memoryMb: 4096));

        self::assertSame(['internal_errors', 3], [$summary->reason, $summary->processed]);
        self::assertTrue($summary->failed());
        self::assertSame(0, $db->table('outbox_deliveries')->where('status', 'in_flight')->count());
        self::assertSame(3, $db->table('outbox_deliveries')->where('attempt_count', 0)->count());
    }

    private function breakLoading(): void
    {
        $endpoints = $this->createStub(EndpointRepository::class);
        $endpoints->method('find')->willThrowException(new \RuntimeException('boom'));
        $this->application()->instance(EndpointRepository::class, $endpoints);
    }
}
