<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\IndependentVerifier;
use PHPUnit\Framework\Attributes\DataProvider;

/** A receiver may deduplicate or hash the body, so a retry must send the same bytes. */
final class EnvelopeBytesStableTest extends HttpDeliveryTestCase
{
    #[DataProvider('engines')]
    public function test_a_retry_sends_the_same_body_with_a_new_attempt_number(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        // Characters that a decode and re-encode would be likely to change.
        $payload = '{"name":"Zoë — 😀","total":10.0,"path":"a/b","list":[],"map":{}}';
        $message = $this->insertMessage($db, ['payload' => $payload, 'payload_bytes' => strlen($payload)]);
        $id = $this->insertDelivery($db, $message, $this->insertEndpoint($db, ['url' => $receiver->url('/fail-once')]));

        $this->deliver($this->claimOne());
        $this->makeDue($db, $id);
        // Long enough for the timestamp in the header to move.
        sleep(1);
        $this->deliver($this->claimOne());

        [$first, $second] = $receiver->requests();
        self::assertSame($first->body, $second->body);
        self::assertStringContainsString('"data":'.$payload.'}', $first->body);
        self::assertSame(['1', '2'], [$first->header('webhook-attempt'), $second->header('webhook-attempt')]);
        self::assertSame($first->header('webhook-id'), $second->header('webhook-id'));
        self::assertGreaterThan((int) $first->header('webhook-timestamp'), (int) $second->header('webhook-timestamp'));
        self::assertNotSame($first->header('webhook-signature'), $second->header('webhook-signature'));

        foreach ([$first, $second] as $request) {
            self::assertTrue(IndependentVerifier::verifies(
                self::SECRET,
                $request->header('webhook-id'),
                $request->header('webhook-timestamp'),
                $request->body,
                $request->header('webhook-signature'),
            ));
        }

        self::assertSame('delivered', $this->delivery($db, $id)['status']);
        self::assertSame(['transient_failure', 'delivered'], array_column($this->attempts($db, $id), 'outcome'));
    }
}
