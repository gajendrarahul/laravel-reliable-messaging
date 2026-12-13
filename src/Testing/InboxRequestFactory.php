<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Testing;

use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\HmacSha256Signer;

/**
 * Builds requests signed the way a sender signs them, for tests of your processors and of
 * your own sources. Signed with the Standard Webhooks scheme, the one LRM verifies by default.
 *
 * ```php
 * $request = InboxRequestFactory::standardWebhooks('whsec_...')->request('{"type":"invoice.paid"}');
 * $this->call('POST', '/webhooks/stripe', [], [], [], $server, $request->body);
 * ```
 */
final class InboxRequestFactory
{
    private int $counter = 0;

    private function __construct(private readonly SigningSecret $secret) {}

    /** @param  string  $secret  a "whsec_..." secret, as listed in the source's "secrets" */
    public static function standardWebhooks(#[\SensitiveParameter] string $secret): self
    {
        return new self(new SigningSecret($secret));
    }

    /**
     * @param  string  $body  sent byte for byte, and signed
     * @param  string|null  $id  the message id the sender gives; a new one each time when null
     * @param  int|null  $timestamp  when it was signed; now when null
     * @param  array<string, string>  $headers  further headers, which are not signed
     */
    public function request(string $body, ?string $id = null, ?int $timestamp = null, array $headers = []): SignedInboxRequest
    {
        $id ??= 'msg_'.++$this->counter.'_'.bin2hex(random_bytes(4));
        $timestamp ??= time();
        $signature = (new HmacSha256Signer)->sign($id, $timestamp, $body, [$this->secret])->headers;

        return new SignedInboxRequest($body, [
            'content-type' => 'application/json',
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $timestamp,
            ...array_change_key_case($signature, CASE_LOWER),
            ...array_change_key_case($headers, CASE_LOWER),
        ]);
    }
}
