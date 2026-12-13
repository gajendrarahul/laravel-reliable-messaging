<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Endpoints\EndpointManager;
use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\IndependentVerifier;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\ReceivedRequest;
use PHPUnit\Framework\Attributes\DataProvider;

/** docs/security/secret-management.md, "Rotation": two signatures during the overlap, one after. */
final class RotationDualSignatureTest extends HttpDeliveryTestCase
{
    private const PREVIOUS = 'whsec_ZmVkY2JhOTg3NjU0MzIxMGZlZGNiYTk4NzY1NDMyMTA=';

    #[DataProvider('engines')]
    public function test_during_the_overlap_the_request_carries_both_signatures(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url(), $this->rotated('2099-01-01 00:00:00') + ['secret_version' => 4]);

        $request = $receiver->requests()[0];
        $entries = explode(' ', $request->header('webhook-signature'));
        self::assertCount(2, $entries);
        // The current secret first, then the previous one.
        self::assertTrue($this->verifies(self::SECRET, $request, $entries[0]));
        self::assertTrue($this->verifies(self::PREVIOUS, $request, $entries[1]));
        self::assertFalse($this->verifies(self::PREVIOUS, $request, $entries[0]));
        self::assertEquals(4, $this->attempts($db, $id)[0]['secret_version']);
        self::assertSame(['delivered', null, null], $this->outcome($db, $id));
    }

    #[DataProvider('engines')]
    public function test_a_receiver_that_only_knows_the_old_secret_still_accepts_it(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $this->sendTo($db, $receiver->url(), $this->rotated('2099-01-01 00:00:00'));

        $request = $receiver->requests()[0];

        self::assertTrue($this->verifies(self::PREVIOUS, $request, $request->header('webhook-signature')));
        self::assertTrue($this->verifies(self::SECRET, $request, $request->header('webhook-signature')));
    }

    #[DataProvider('engines')]
    public function test_after_the_overlap_only_the_new_secret_signs(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $this->sendTo($db, $receiver->url(), $this->rotated('2000-01-01 00:00:00'));

        $request = $receiver->requests()[0];
        self::assertCount(1, explode(' ', $request->header('webhook-signature')));
        self::assertTrue($this->verifies(self::SECRET, $request, $request->header('webhook-signature')));
        self::assertFalse($this->verifies(self::PREVIOUS, $request, $request->header('webhook-signature')));
    }

    #[DataProvider('engines')]
    public function test_an_endpoint_that_was_never_rotated_sends_one_signature(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $this->sendTo($db, $receiver->url());

        self::assertCount(1, explode(' ', $receiver->requests()[0]->header('webhook-signature')));
    }

    #[DataProvider('engines')]
    public function test_a_previous_secret_that_cannot_be_read_stops_the_delivery(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url(), ['previous_secret_encrypted' => 'not a ciphertext', 'previous_secret_expires_at' => '2099-01-01 00:00:00']);

        self::assertSame(['dead_lettered', 'configuration', 'secret_decrypt_failed'], $this->outcome($db, $id));
        self::assertSame([], $receiver->requests());
    }

    #[DataProvider('engines')]
    public function test_a_rotation_through_the_manager_is_signed_with_both_secrets(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        config()->set('reliable-messaging.security.allowed_ports', [443, $receiver->port]);
        $created = $this->application()->make(EndpointManager::class);
        $tenant = new TenantContext('default', 'lrm');

        $endpoint = $created->create($tenant, new EndpointDefinition('rotating', $receiver->url(), ['*']), 'user:1');
        $rotated = $created->rotateSecret($tenant, $endpoint->id, 'user:1', overlapSeconds: 3600);
        [$delivery] = $this->pending($db, 1, [], $endpoint->id->value);
        $this->deliver($this->claimOne());

        $request = $receiver->requests()[0];
        $entries = explode(' ', $request->header('webhook-signature'));
        self::assertCount(2, $entries);
        self::assertTrue($this->verifies($rotated->secret, $request, $entries[0]));
        self::assertTrue($this->verifies($endpoint->secret, $request, $entries[1]));
        self::assertEquals($rotated->version, $this->attempts($db, $delivery)[0]['secret_version']);
    }

    /**
     * @return array<string, mixed> endpoint columns: the current secret is SECRET, the previous one PREVIOUS
     */
    private function rotated(string $previousExpiresAt): array
    {
        return [
            'previous_secret_encrypted' => $this->application()->make(SecretCipher::class)->encrypt(new SigningSecret(self::PREVIOUS)),
            'previous_secret_expires_at' => $previousExpiresAt,
        ];
    }

    private function verifies(string $secret, ReceivedRequest $request, string $header): bool
    {
        return IndependentVerifier::verifies($secret, $request->header('webhook-id'), $request->header('webhook-timestamp'), $request->body, $header);
    }
}
