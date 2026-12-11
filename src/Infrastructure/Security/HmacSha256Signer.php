<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Security;

use Gajendrarahul\ReliableMessaging\Contracts\SignatureSigner;
use Gajendrarahul\ReliableMessaging\Domain\Security\SignatureHeaders;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;

/**
 * The Standard Webhooks format (docs/security/hmac-signatures.md): HMAC-SHA256
 * over "{id}.{timestamp}.{body}", keyed with the decoded secret.
 */
final class HmacSha256Signer implements SignatureSigner
{
    public function sign(string $messageId, int $timestamp, string $body, array $secrets): SignatureHeaders
    {
        $content = "{$messageId}.{$timestamp}.{$body}";

        return new SignatureHeaders(['webhook-signature' => implode(' ', array_map(
            static fn (SigningSecret $secret): string => 'v1,'.base64_encode(hash_hmac(
                'sha256',
                $content,
                // SigningSecret has already checked that this decodes.
                (string) base64_decode(substr($secret->reveal(), strlen('whsec_')), true),
                true,
            )),
            $secrets,
        ))]);
    }

    public function scheme(): string
    {
        return 'standard_webhooks_v1';
    }
}
