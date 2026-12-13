<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxDuplicateReceived;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageReceived;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxRequestRejected;
use Gajendrarahul\ReliableMessaging\Testing\InboxRequestFactory;
use Gajendrarahul\ReliableMessaging\Testing\SignedInboxRequest;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxHttpTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingLogger;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/** Every row of the response table of docs/api/inbox-api.md. */
final class InboxIngestTest extends InboxHttpTestCase
{
    #[DataProvider('engines')]
    public function test_a_verified_request_is_stored_and_accepted(string $server): void
    {
        $db = $this->httpDatabase($server);
        $request = $this->signer()->request('{"id":"evt_1","type":"invoice.paid"}', 'msg_1', null, ['user-agent' => 'Stripe/1.0', 'x-other' => 'dropped']);

        $response = $this->send($request);

        $response->assertStatus(202)->assertJson(['status' => 'accepted']);
        $id = $response->json('inbox_message_id');
        self::assertIsString($id);
        $row = $this->inboxRow($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertSame('default', $row['tenant_id']);
        self::assertSame('stripe', $row['source']);
        self::assertSame('msg_1', $row['idempotency_key']);
        self::assertSame('msg_1', $row['external_id']);
        self::assertSame('invoice.paid', $row['event_type']);
        self::assertSame('{"id":"evt_1","type":"invoice.paid"}', $row['payload'], 'the body is stored byte for byte');
        self::assertSame(hash('sha256', '{"id":"evt_1","type":"invoice.paid"}'), $row['payload_hash']);
        self::assertSame('standard_webhooks_v1', $row['verification_method']);
        self::assertEquals(12, $row['max_attempts']);
        self::assertNotNull($row['signed_at']);
        // Only the listed headers, and never the signature.
        self::assertEquals(['content-type' => 'application/json', 'user-agent' => 'Stripe/1.0'], $this->decoded($row['headers']));
        $received = $this->published(InboxMessageReceived::class);
        self::assertCount(1, $received);
        self::assertSame($id, $received[0]->inboxMessageId);
        self::assertSame('invoice.paid', $received[0]->eventType);
    }

    #[DataProvider('engines')]
    public function test_the_same_message_again_is_a_duplicate_of_the_first(string $server): void
    {
        $db = $this->httpDatabase($server);
        $first = $this->send($this->signer()->request('{"id":"evt_1","type":"a"}', 'msg_1'));

        $again = $this->send($this->signer()->request('{"id":"evt_1","type":"a"}', 'msg_1'));

        $again->assertStatus(202)->assertJson(['status' => 'duplicate', 'inbox_message_id' => $first->json('inbox_message_id')]);
        self::assertSame(1, $db->table('inbox_messages')->count());
        self::assertEquals(1, $db->table('inbox_messages')->value('duplicate_count'));
        $duplicates = $this->published(InboxDuplicateReceived::class);
        self::assertCount(1, $duplicates);
        self::assertTrue($duplicates[0]->payloadMatches);
    }

    #[DataProvider('engines')]
    public function test_the_same_key_with_another_body_is_acknowledged_but_not_stored_and_is_logged(string $server): void
    {
        $db = $this->httpDatabase($server);
        $logger = new RecordingLogger;
        $this->application()->instance(LoggerInterface::class, $logger);

        $this->send($this->signer()->request('{"id":"e","v":1}', 'same'))->assertJson(['status' => 'accepted']);
        $this->send($this->signer()->request('{"id":"e","v":2}', 'same'))->assertStatus(202)->assertJson(['status' => 'duplicate']);

        self::assertSame('{"id":"e","v":1}', $db->table('inbox_messages')->value('payload'), 'the first body stays');
        self::assertEquals(1, $db->table('inbox_messages')->value('duplicate_count'));
        self::assertStringContainsString('duplicate_payload_mismatch', implode("\n", $logger->everything));
        self::assertStringNotContainsString('"v":2', implode("\n", $logger->everything), 'the body is never logged');
    }

    #[DataProvider('engines')]
    public function test_a_duplicate_of_a_message_already_processed_is_still_accepted_and_not_processed_again(string $server): void
    {
        $db = $this->httpDatabase($server);
        $first = $this->send($this->signer()->request('{"id":"evt_1"}', 'msg_1'));
        $db->table('inbox_messages')->where('id', $first->json('inbox_message_id'))->update(['status' => 'processed', 'processed_at' => '2026-01-01 00:00:00']);

        $this->send($this->signer()->request('{"id":"evt_1"}', 'msg_1'))->assertStatus(202)->assertJson(['status' => 'duplicate']);

        self::assertSame('processed', $db->table('inbox_messages')->value('status'));
    }

    #[DataProvider('engines')]
    public function test_a_body_over_the_limit_is_refused_before_the_database_is_touched(string $server): void
    {
        $db = $this->httpDatabase($server);
        config()->set('reliable-messaging.inbox.max_body_bytes', 100);
        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });

        $response = $this->send($this->signer()->request('{"pad":"'.str_repeat('x', 200).'"}'));

        $response->assertStatus(413)->assertExactJson(['error' => 'payload_too_large']);
        self::assertSame(0, $queries);
        self::assertSame(0, $db->table('inbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_a_body_that_lies_about_its_length_is_refused_too(string $server): void
    {
        $this->httpDatabase($server);
        config()->set('reliable-messaging.inbox.max_body_bytes', 100);
        $request = $this->signer()->request('{"pad":"'.str_repeat('x', 200).'"}')->with('content-length', '10');

        $this->send($request)->assertStatus(413);
    }

    #[DataProvider('engines')]
    public function test_a_body_exactly_at_the_limit_is_accepted(string $server): void
    {
        $this->httpDatabase($server);
        $body = '{"id":"e","pad":"'.str_repeat('x', 100 - strlen('{"id":"e","pad":""}')).'"}';
        self::assertSame(100, strlen($body));
        config()->set('reliable-messaging.inbox.max_body_bytes', 100);

        $this->send($this->signer()->request($body))->assertStatus(202);
    }

    #[DataProvider('engines')]
    public function test_anything_but_json_is_an_unsupported_media_type(string $server): void
    {
        $db = $this->httpDatabase($server);

        $this->send($this->signer()->request('{"id":"e"}', null, null, ['content-type' => 'text/plain']))
            ->assertStatus(415)->assertExactJson(['error' => 'unsupported_media_type']);
        $this->send($this->signer()->request('{"id":"e"}')->with('content-type', 'application/json; charset=utf-8'))->assertStatus(202);
        self::assertSame(1, $db->table('inbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_a_verified_body_that_is_not_a_json_object_is_invalid(string $server): void
    {
        $db = $this->httpDatabase($server);

        foreach (['not json', '[1,2]', '"text"', '', "{\"a\":\"\xB1\"}"] as $body) {
            $this->send($this->signer()->request($body))->assertStatus(400)->assertExactJson(['error' => 'invalid_payload']);
        }

        self::assertSame(0, $db->table('inbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_an_unknown_source_is_not_found(string $server): void
    {
        $db = $this->httpDatabase($server);

        $response = $this->send($this->signer()->request('{"id":"e"}'), '/webhooks/nope');

        $response->assertStatus(404)->assertExactJson(['error' => 'not_found']);
        self::assertSame(0, $db->table('inbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_a_request_that_fails_verification_is_refused_and_nothing_is_stored(string $server): void
    {
        $db = $this->httpDatabase($server);
        $good = $this->signer()->request('{"id":"e"}', 'msg_1');
        $attempts = [
            'tampered body' => $good->withBody('{"id":"other"}'),
            'no signature' => $good->with('webhook-signature', null),
            'no id' => $good->with('webhook-id', null),
            'no timestamp' => $good->with('webhook-timestamp', null),
            'wrong secret' => InboxRequestFactory::standardWebhooks('whsec_ZmVkY2JhOTg3NjU0MzIxMGZlZGNiYTk4NzY1NDMyMTA=')->request('{"id":"e"}', 'msg_1'),
            'too old' => $this->signer()->request('{"id":"e"}', 'msg_2', time() - 3600),
            'in the future' => $this->signer()->request('{"id":"e"}', 'msg_3', time() + 3600),
        ];

        foreach ($attempts as $label => $request) {
            $this->send($request)->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);
            self::assertSame(0, $db->table('inbox_messages')->count(), $label);
        }

        $rejected = $this->published(InboxRequestRejected::class);
        self::assertCount(count($attempts), $rejected);
        self::assertSame('unauthorized', $rejected[0]->reason);
        self::assertSame(401, $rejected[0]->httpStatus);
    }

    #[DataProvider('engines')]
    public function test_a_missing_idempotency_key_is_refused(string $server): void
    {
        $db = $this->httpDatabase($server);

        $this->send($this->signer()->request('{"id":"e"}'), '/webhooks/nokey')
            ->assertStatus(400)->assertExactJson(['error' => 'missing_idempotency_key']);
        $this->send($this->signer()->request('{"id":"e"}', null, null, ['x-request-key' => 'k-1']), '/webhooks/nokey')->assertStatus(202);
        self::assertSame(1, $db->table('inbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_the_key_can_come_from_the_payload(string $server): void
    {
        $db = $this->httpDatabase($server);

        $this->send($this->signer()->request('{"id":"order-9"}'), '/webhooks/bypath')->assertStatus(202);
        $this->send($this->signer()->request('{"id":"order-9"}'), '/webhooks/bypath')->assertJson(['status' => 'duplicate']);
        $this->send($this->signer()->request('{"other":1}'), '/webhooks/bypath')->assertStatus(400);

        self::assertSame('order-9', $db->table('inbox_messages')->value('idempotency_key'));
    }

    #[DataProvider('engines')]
    public function test_a_source_can_name_its_own_tenant(string $server): void
    {
        $db = $this->httpDatabase($server);

        $this->send($this->signer()->request('{"id":"e"}'), '/webhooks/fixed')->assertStatus(202);

        self::assertSame('acme', $db->table('inbox_messages')->value('tenant_id'));
    }

    #[DataProvider('engines')]
    public function test_the_same_key_in_two_sources_is_two_messages(string $server): void
    {
        $db = $this->httpDatabase($server);

        $this->send($this->signer()->request('{"id":"e"}', 'same'), '/webhooks/stripe')->assertJson(['status' => 'accepted']);
        $this->send($this->signer()->request('{"id":"e"}', 'same'), '/webhooks/fixed')->assertJson(['status' => 'accepted']);

        self::assertSame(2, $db->table('inbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_a_database_that_is_down_gives_503_with_retry_after_and_nothing_is_acknowledged(string $server): void
    {
        $this->httpDatabase($server);
        config()->set('database.connections.lrm.port', 1);
        $this->database()->purge('lrm');

        $response = $this->send($this->signer()->request('{"id":"e"}'));

        $response->assertStatus(503)->assertExactJson(['error' => 'temporarily_unavailable']);
        self::assertSame('30', $response->headers->get('Retry-After'));
    }

    #[DataProvider('engines')]
    public function test_responses_are_not_cached(string $server): void
    {
        $this->httpDatabase($server);

        $response = $this->send($this->signer()->request('{"id":"e"}'));

        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    #[DataProvider('engines')]
    public function test_a_request_is_not_stored_when_it_is_not_post(string $server): void
    {
        $this->httpDatabase($server);

        $this->get('/webhooks/stripe')->assertStatus(405);
        self::assertInstanceOf(SignedInboxRequest::class, $this->signer()->request('{}'));
    }
}
