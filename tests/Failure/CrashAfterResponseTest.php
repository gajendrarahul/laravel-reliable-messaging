<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\TestCertificates;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** FI-2 (docs/testing/failure-injection.md): at-least-once, seen from the receiver. */
#[RequiresPhpExtension('posix')]
final class CrashAfterResponseTest extends HttpDeliveryTestCase
{
    #[DataProvider('engines')]
    public function test_fi2_dying_after_the_response_means_the_receiver_gets_it_twice(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        [$id] = $this->pending($db, 1, endpoint: $this->insertEndpoint($db, ['url' => $receiver->url()]));

        WorkerProcesses::run(1, 'work', $server, json_encode(['http' => TestCertificates::get()->authority], JSON_THROW_ON_ERROR));

        // The receiver accepted it, and the database knows nothing about that.
        self::assertCount(1, $receiver->requests());
        self::assertSame('in_flight', $this->delivery($db, $id)['status']);
        self::assertSame([], $this->attempts($db, $id));

        $this->expireLease($db, $id);
        $this->recover();
        $this->makeDue($db, $id);
        $this->work();

        [$first, $second] = $receiver->requests();
        // The same id both times, which is how the receiver can tell.
        self::assertSame($first->header('webhook-id'), $second->header('webhook-id'));
        self::assertSame($first->body, $second->body);
        self::assertSame(['1', '2'], [$first->header('webhook-attempt'), $second->header('webhook-attempt')]);
        self::assertSame('delivered', $this->delivery($db, $id)['status']);
        self::assertSame(['abandoned', 'delivered'], array_column($this->attempts($db, $id), 'outcome'));
        self::assertSame('completed', $this->messageStatusOf($db, $id));
    }
}
