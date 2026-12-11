<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

/**
 * Checks a signature the way a receiver would, written from
 * docs/security/hmac-signatures.md without looking at the signer. HMAC is built
 * from its definition (RFC 2104) rather than with hash_hmac(), so the two share
 * nothing but SHA-256.
 */
final class IndependentVerifier
{
    private const BLOCK = 64;

    public static function verifies(string $secret, string $id, string $timestamp, string $body, string $header): bool
    {
        $key = (string) base64_decode((string) preg_replace('/\Awhsec_/', '', $secret), true);
        $key = str_pad(strlen($key) > self::BLOCK ? hash('sha256', $key, true) : $key, self::BLOCK, "\0");
        $inner = hash('sha256', ($key ^ str_repeat("\x36", self::BLOCK)).$id.'.'.$timestamp.'.'.$body, true);
        $expected = base64_encode(hash('sha256', ($key ^ str_repeat("\x5c", self::BLOCK)).$inner, true));

        foreach (explode(' ', $header) as $candidate) {
            [$version, $value] = explode(',', $candidate, 2) + ['', ''];

            if ($version === 'v1' && hash_equals($expected, $value)) {
                return true;
            }
        }

        return false;
    }
}
