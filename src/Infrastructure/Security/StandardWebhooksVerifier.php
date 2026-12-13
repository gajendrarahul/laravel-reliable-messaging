<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Security;

use Gajendrarahul\ReliableMessaging\Contracts\InboundSignatureVerifier;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\RejectionReason;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\VerificationResult;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecret;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;

/**
 * Verifies the Standard Webhooks scheme (docs/security/hmac-signatures.md): the
 * signature is HMAC-SHA256 over "{id}.{timestamp}.{raw body}", the header lists
 * "v1,{base64}" entries separated by spaces, and any one entry that matches any
 * configured secret is enough, which is what lets a sender rotate secrets.
 */
final class StandardWebhooksVerifier implements InboundSignatureVerifier
{
    /** More than a sender with a few secrets in rotation will ever send. */
    private const MAX_HEADER_BYTES = 2048;

    private const MAX_ENTRIES = 16;

    public function __construct(
        private readonly Clock $clock,
        private readonly int $toleranceSeconds,
    ) {}

    public function verify(InboundRequest $request, SourceDefinition $source, InboundSecrets $secrets): VerificationResult
    {
        $id = $request->headers['webhook-id'] ?? '';
        $timestamp = $request->headers['webhook-timestamp'] ?? '';
        $header = $request->headers['webhook-signature'] ?? '';

        if ($id === '' || $timestamp === '' || $header === '') {
            return VerificationResult::rejected(RejectionReason::MissingHeaders);
        }

        // The id is part of the signed text, so it must not be able to blur where the timestamp starts.
        if (preg_match('/\A[\x21-\x7e]{1,255}\z/', $id) !== 1 || str_contains($id, '.') || strlen($header) > self::MAX_HEADER_BYTES) {
            return VerificationResult::rejected(RejectionReason::Malformed);
        }

        if (preg_match('/\A\d{1,15}\z/', $timestamp) !== 1
            || abs($this->clock->now()->getTimestamp() - (int) $timestamp) > $this->toleranceSeconds) {
            return VerificationResult::rejected(RejectionReason::TimestampOutOfTolerance);
        }

        $offered = $this->offered($header);
        $content = "{$id}.{$timestamp}.{$request->body}";
        $matched = false;

        // Every secret and every offered value is compared, whatever matches first.
        foreach ($secrets->all() as $secret) {
            $key = $this->key($secret);

            if ($key === null) {
                continue;
            }

            $expected = base64_encode(hash_hmac('sha256', $content, $key, true));

            foreach ($offered as $candidate) {
                $matched = hash_equals($expected, $candidate) || $matched;
            }
        }

        return $matched
            ? VerificationResult::verified($id, (new \DateTimeImmutable('@'.$timestamp)))
            : VerificationResult::rejected(RejectionReason::BadSignature);
    }

    public function method(): string
    {
        return 'standard_webhooks_v1';
    }

    /**
     * The values of the "v1," entries. Other versions, such as the asymmetric "v2a", are not ours to check.
     *
     * @return list<string>
     */
    private function offered(string $header): array
    {
        $values = [];

        foreach (array_slice(array_values(array_filter(explode(' ', $header), static fn (string $entry): bool => $entry !== '')), 0, self::MAX_ENTRIES) as $entry) {
            if (str_starts_with($entry, 'v1,')) {
                $values[] = substr($entry, 3);
            }
        }

        return $values;
    }

    /**
     * The key bytes of a "whsec_" secret that is 24 to 64 bytes long, or null for a secret that is not one.
     */
    private function key(InboundSecret $secret): ?string
    {
        $value = $secret->reveal();

        if (! str_starts_with($value, 'whsec_')) {
            return null;
        }

        $key = base64_decode(substr($value, 6), true);

        return $key !== false && strlen($key) >= 24 && strlen($key) <= 64 ? $key : null;
    }
}
