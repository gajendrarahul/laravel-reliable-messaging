<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryAttemptFailed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliverySucceeded;
use Gajendrarahul\ReliableMessaging\Infrastructure\Http\HttpTransportDriver;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\IndependentVerifier;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\TestCertificates;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class HttpDeliverySuccessTest extends HttpDeliveryTestCase
{
    #[DataProvider('engines')]
    public function test_a_message_arrives_signed_and_is_marked_delivered(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url('/hook?token=abc'), ['secret_version' => 3, 'config_version' => 7]);

        $requests = $receiver->requests();
        self::assertCount(1, $requests);
        self::assertSame(['POST', '/hook?token=abc'], [$requests[0]->method, $requests[0]->target]);
        $message = $this->text($this->delivery($db, $id)['message_id']);
        self::assertSame($message, $requests[0]->header('webhook-id'));
        self::assertTrue(IndependentVerifier::verifies(
            self::SECRET,
            $requests[0]->header('webhook-id'),
            $requests[0]->header('webhook-timestamp'),
            $requests[0]->body,
            $requests[0]->header('webhook-signature'),
        ), 'The signature does not match what arrived.');

        self::assertSame(['delivered', null, null], $this->outcome($db, $id));
        $attempt = $this->attempts($db, $id)[0];
        self::assertSame('delivered', $attempt['outcome']);
        self::assertEquals(200, $attempt['http_status']);
        self::assertSame('ok', $attempt['response_excerpt']);
        self::assertEquals(3, $attempt['secret_version']);
        self::assertEquals(7, $attempt['endpoint_config_version']);
        self::assertNotNull($attempt['duration_ms']);
        self::assertSame('completed', $this->messageStatusOf($db, $id));

        $events = $this->published(DeliverySucceeded::class);
        self::assertCount(1, $events);
        self::assertSame(
            [$message, $id, 1, 200, 'default'],
            [$events[0]->messageId, $events[0]->deliveryId, $events[0]->attempt, $events[0]->httpStatus, $events[0]->tenantId],
        );
        self::assertSame([], $this->published(DeliveryAttemptFailed::class));
    }

    #[DataProvider('engines')]
    public function test_a_failure_is_announced_once_it_is_stored(string $server): void
    {
        $db = $this->httpDatabase($server);

        $id = $this->sendTo($db, $this->receiver()->url('/status/503'));

        self::assertSame(['pending', 'transient', 'http_503'], $this->outcome($db, $id));
        $events = $this->published(DeliveryAttemptFailed::class);
        self::assertCount(1, $events);
        self::assertSame(
            [$id, 1, 'transient', 'http_503', 503],
            [$events[0]->deliveryId, $events[0]->attempt, $events[0]->failureClass, $events[0]->failureCode, $events[0]->httpStatus],
        );
        self::assertSame([], $this->published(DeliverySucceeded::class));
    }

    /** Invariant C2, with a real request on the wire. */
    #[DataProvider('engines')]
    public function test_nothing_is_sent_inside_a_transaction(string $server): void
    {
        $db = $this->httpDatabase($server);
        $watching = new class(new HttpTransportDriver(caBundle: TestCertificates::get()->authority), $db) implements TransportDriver
        {
            /** @var list<array{int, bool}> */
            public array $transactions = [];

            public function __construct(private readonly TransportDriver $http, private readonly Connection $db) {}

            public function name(): string
            {
                return $this->http->name();
            }

            public function send(TransportRequest $request): TransportResult
            {
                $this->transactions[] = [$this->db->transactionLevel(), $this->db->getPdo()->inTransaction()];

                return $this->http->send($request);
            }
        };
        $this->application()->instance(TransportDriver::class, $watching);
        $this->pending($db, 3, endpoint: $this->insertEndpoint($db, ['url' => $this->receiver()->url()]));

        $this->work();

        self::assertSame(array_fill(0, 3, [0, false]), $watching->transactions);
        self::assertSame(3, $db->table('outbox_deliveries')->where('status', 'delivered')->count());
    }

    #[DataProvider('engines')]
    public function test_plain_http_works_when_both_flags_allow_it(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->plainReceiver();

        $id = $this->sendTo($db, $receiver->url(), ['allow_insecure_http' => true]);

        self::assertSame(['delivered', null, null], $this->outcome($db, $id));
        self::assertCount(1, $receiver->requests());
    }
}
