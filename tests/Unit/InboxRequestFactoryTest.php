<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\RejectionReason;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecret;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\StandardWebhooksVerifier;
use Gajendrarahul\ReliableMessaging\Testing\InboxRequestFactory;
use Gajendrarahul\ReliableMessaging\Tests\Support\SettableClock;
use PHPUnit\Framework\TestCase;

/** The public factory makes requests the real verifier accepts, and only for the right secret. */
final class InboxRequestFactoryTest extends TestCase
{
    private const SECRET = 'whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private const OTHER = 'whsec_ZmVkY2JhOTg3NjU0MzIxMGZlZGNiYTk4NzY1NDMyMTA=';

    public function test_a_request_it_makes_verifies_against_the_real_verifier(): void
    {
        $request = InboxRequestFactory::standardWebhooks(self::SECRET)->request('{"type":"invoice.paid"}', 'msg_42');

        $result = $this->verifier()->verify($request->inbound(), new SourceDefinition('stripe'), $this->secrets(self::SECRET));

        self::assertTrue($result->isVerified());
        self::assertSame('msg_42', $result->externalId);
        self::assertSame('{"type":"invoice.paid"}', $request->body);
    }

    public function test_it_does_not_verify_for_another_secret_or_after_the_body_changes(): void
    {
        $request = InboxRequestFactory::standardWebhooks(self::SECRET)->request('{"a":1}', 'msg_1');

        self::assertSame(RejectionReason::BadSignature, $this->verifier()->verify($request->inbound(), new SourceDefinition('x'), $this->secrets(self::OTHER))->reason);
        self::assertSame(RejectionReason::BadSignature, $this->verifier()->verify($request->withBody('{"a":2}')->inbound(), new SourceDefinition('x'), $this->secrets(self::SECRET))->reason);
    }

    public function test_a_stale_timestamp_and_a_removed_signature_are_refused(): void
    {
        $factory = InboxRequestFactory::standardWebhooks(self::SECRET);

        $stale = $factory->request('{}', 'msg_1', time() - 86_400);
        self::assertSame(RejectionReason::TimestampOutOfTolerance, $this->verifier()->verify($stale->inbound(), new SourceDefinition('x'), $this->secrets(self::SECRET))->reason);

        $unsigned = $factory->request('{}', 'msg_2')->with('webhook-signature', null);
        self::assertSame(RejectionReason::MissingHeaders, $this->verifier()->verify($unsigned->inbound(), new SourceDefinition('x'), $this->secrets(self::SECRET))->reason);
    }

    public function test_each_request_gets_its_own_id_unless_one_is_given(): void
    {
        $factory = InboxRequestFactory::standardWebhooks(self::SECRET);

        self::assertNotSame($factory->request('{}')->headers['webhook-id'], $factory->request('{}')->headers['webhook-id']);
        self::assertSame('given', $factory->request('{}', 'given')->headers['webhook-id']);
    }

    private function verifier(): StandardWebhooksVerifier
    {
        return new StandardWebhooksVerifier(new SettableClock(time()), 300);
    }

    private function secrets(string ...$secrets): InboundSecrets
    {
        return new InboundSecrets(...array_map(static fn (string $secret): InboundSecret => new InboundSecret($secret), $secrets));
    }
}
