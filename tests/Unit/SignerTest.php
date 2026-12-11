<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\HmacSha256Signer;
use Gajendrarahul\ReliableMessaging\Tests\Support\IndependentVerifier;
use PHPUnit\Framework\TestCase;

final class SignerTest extends TestCase
{
    private const SECRET = 'whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private const PREVIOUS = 'whsec_ZmVkY2JhOTg3NjU0MzIxMGZlZGNiYTk4NzY1NDMyMTA=';

    /** The expected value was computed with Python's hmac module. */
    public function test_it_signs_the_id_timestamp_and_body(): void
    {
        $headers = (new HmacSha256Signer)->sign('msg_1', 1_700_000_000, '{"a":1}', [new SigningSecret(self::SECRET)])->headers;

        self::assertSame(['webhook-signature' => 'v1,rkwp5YuvdrMkcu0ZhuMsXoTg44mHAr1Q0+FFgFpXsjY='], $headers);
    }

    public function test_an_independent_receiver_accepts_it_and_rejects_any_change(): void
    {
        $body = '{"name":"Zoë — 😀"}';
        $header = (new HmacSha256Signer)->sign('msg_2', 1_700_000_000, $body, [new SigningSecret(self::SECRET)])->headers['webhook-signature'];

        self::assertTrue(IndependentVerifier::verifies(self::SECRET, 'msg_2', '1700000000', $body, $header));
        self::assertFalse(IndependentVerifier::verifies(self::SECRET, 'msg_3', '1700000000', $body, $header));
        self::assertFalse(IndependentVerifier::verifies(self::SECRET, 'msg_2', '1700000001', $body, $header));
        self::assertFalse(IndependentVerifier::verifies(self::SECRET, 'msg_2', '1700000000', $body.' ', $header));
        self::assertFalse(IndependentVerifier::verifies(self::PREVIOUS, 'msg_2', '1700000000', $body, $header));
    }

    /** Needed for secret rotation: the current signature first, then the previous one. */
    public function test_several_secrets_give_several_signatures(): void
    {
        $header = (new HmacSha256Signer)
            ->sign('msg_4', 1_700_000_000, '{}', [new SigningSecret(self::SECRET), new SigningSecret(self::PREVIOUS)])
            ->headers['webhook-signature'];

        $parts = explode(' ', $header);
        self::assertCount(2, $parts);
        self::assertTrue(IndependentVerifier::verifies(self::SECRET, 'msg_4', '1700000000', '{}', $parts[0]));
        self::assertTrue(IndependentVerifier::verifies(self::PREVIOUS, 'msg_4', '1700000000', '{}', $parts[1]));
    }

    public function test_it_names_its_scheme(): void
    {
        self::assertSame('standard_webhooks_v1', (new HmacSha256Signer)->scheme());
    }
}
