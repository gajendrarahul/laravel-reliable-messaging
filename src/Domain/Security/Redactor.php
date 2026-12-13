<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Security;

/**
 * Cleans text that came from outside before it is stored: response excerpts and
 * transport errors. A receiver can echo anything back, including our own secret
 * or signature. Pure.
 *
 * The rules of docs/security/secure-logging.md: the secrets it is told about in
 * every encoding, then the shapes of credentials ({@see RedactionRules::PATTERNS}),
 * then control characters and the size limit.
 */
final class Redactor
{
    private const SECRET = '[redacted:secret]';

    private const SIGNATURE = '[redacted:signature]';

    private const TRUNCATED = '…[truncated]';

    /** The shortest piece of a secret worth removing from the end of cut-off text. */
    private const MIN_PARTIAL = 6;

    /**
     * @param  list<SigningSecret>  $secrets  removed wherever they appear, in any encoding
     * @param  list<string>  $signatures  the values sent in the signature header
     * @param  bool  $cut  the text is the start of something longer, so it may end part-way through a secret
     */
    public function redact(string $text, int $maxBytes, array $secrets = [], array $signatures = [], bool $cut = false): string
    {
        $needles = [];

        foreach ($secrets as $secret) {
            $encoded = substr($secret->reveal(), strlen('whsec_'));
            $key = (string) base64_decode($encoded, true);

            // The whole secret, its key as base64 (plain, unpadded, URL-safe), as hex, and the bytes themselves.
            foreach ([$secret->reveal(), $encoded, rtrim($encoded, '='), strtr(rtrim($encoded, '='), '+/', '-_'), bin2hex($key), strtoupper(bin2hex($key)), $key] as $form) {
                $needles[$form] = self::SECRET;
            }
        }

        foreach ($signatures as $header) {
            foreach (array_filter(explode(' ', $header)) as $signature) {
                $needles[$signature] = self::SIGNATURE;
                $needles[substr($signature, (int) strpos($signature, ',') + 1)] = self::SIGNATURE;
            }
        }

        // JSON usually writes "/" as "\/", and error pages are often JSON.
        foreach ($needles as $needle => $replacement) {
            $needles[str_replace('/', '\\/', (string) $needle)] = $replacement;
        }

        // The longest first, so a whole value is replaced before any part of it.
        uksort($needles, static fn (int|string $a, int|string $b): int => strlen((string) $b) <=> strlen((string) $a));

        // Before anything else touches the text, so that the key's own bytes are still found in it.
        foreach ($needles as $needle => $replacement) {
            $text = str_replace((string) $needle, $replacement, $text);
        }

        // Control characters could forge log lines, and PostgreSQL cannot store a null byte.
        $text = (string) preg_replace('/[\x00-\x1f\x7f]/', ' ', mb_scrub($text, 'UTF-8'));

        foreach (RedactionRules::PATTERNS as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }

        if ($cut) {
            $text = $this->withoutPartial($text, array_map(strval(...), array_keys($needles)));
        }

        if (strlen($text) <= $maxBytes) {
            return $text;
        }

        return $maxBytes <= strlen(self::TRUNCATED)
            ? mb_strcut($text, 0, $maxBytes, 'UTF-8')
            : mb_strcut($text, 0, $maxBytes - strlen(self::TRUNCATED), 'UTF-8').self::TRUNCATED;
    }

    /**
     * @param  list<string>  $needles
     */
    private function withoutPartial(string $text, array $needles): string
    {
        $drop = 0;

        foreach ($needles as $needle) {
            for ($length = min(strlen($needle) - 1, strlen($text)); $length >= self::MIN_PARTIAL && $length > $drop; $length--) {
                if (str_ends_with($text, substr($needle, 0, $length))) {
                    $drop = $length;
                }
            }
        }

        return $drop === 0 ? $text : substr($text, 0, -$drop);
    }
}
