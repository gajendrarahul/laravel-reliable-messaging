<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Security;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\RejectionReason;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\VerificationResult;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecret;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\HmacSha256Signer;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\StandardWebhooksVerifier;
use Gajendrarahul\ReliableMessaging\Tests\Support\SettableClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VerifierTest extends TestCase
{
    private const NOW = 1_700_000_000;

    private const CURRENT = 'whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private const OLD = 'whsec_ZmVkY2JhOTg3NjU0MzIxMGZlZGNiYTk4NzY1NDMyMTA=';

    private const BODY = '{"type":"x"}';

    public function test_a_request_signed_by_the_signer_is_accepted(): void
    {
        $result = $this->verifyHeaders($this->headers([self::CURRENT]), [self::CURRENT]);

        self::assertTrue($result->isVerified());
        self::assertSame('msg_1', $result->externalId);
        self::assertSame(self::NOW, $result->signedAt?->getTimestamp());
    }

    public function test_the_result_names_the_scheme(): void
    {
        self::assertSame('standard_webhooks_v1', (new StandardWebhooksVerifier(new SettableClock(self::NOW), 300))->method());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function missingHeader(): array
    {
        return ['id' => ['webhook-id'], 'timestamp' => ['webhook-timestamp'], 'signature' => ['webhook-signature']];
    }

    #[DataProvider('missingHeader')]
    public function test_a_missing_header_is_rejected(string $name): void
    {
        $headers = $this->headers([self::CURRENT]);
        unset($headers[$name]);

        self::assertSame(RejectionReason::MissingHeaders, $this->verifyHeaders($headers, [self::CURRENT])->reason);

        $headers[$name] = '';

        self::assertSame(RejectionReason::MissingHeaders, $this->verifyHeaders($headers, [self::CURRENT])->reason);
    }

    /**
     * @return array<string, array{int}> seconds from now, and whether it should pass
     */
    public static function timestamps(): array
    {
        return [
            'now' => [0],
            'the edge of the past' => [-300],
            'the edge of the future' => [300],
            'a second too old' => [-301],
            'a second too new' => [301],
            'a day old' => [-86400],
            'far ahead' => [10 * 365 * 86400],
        ];
    }

    #[DataProvider('timestamps')]
    public function test_the_timestamp_must_be_within_the_tolerance(int $offset): void
    {
        $timestamp = self::NOW + $offset;
        $headers = $this->headers([self::CURRENT], $timestamp);
        $result = $this->verifyHeaders($headers, [self::CURRENT]);

        if (abs($offset) <= 300) {
            self::assertTrue($result->isVerified());
        } else {
            self::assertSame(RejectionReason::TimestampOutOfTolerance, $result->reason);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notTimestamps(): array
    {
        $values = ['letters' => 'abc', 'a float' => '1700000000.5', 'negative' => '-1700000000', 'a sign' => '+1700000000', 'hexadecimal' => '0x65536e00',
            'exponent' => '1.7e9', 'a space' => ' 1700000000', 'trailing text' => '1700000000x', 'a newline' => "1700000000\n", 'too long' => str_repeat('9', 40), 'zero' => '0'];

        return array_map(static fn (string $v): array => [$v], $values);
    }

    #[DataProvider('notTimestamps')]
    public function test_a_timestamp_that_is_not_a_plain_integer_is_rejected(string $timestamp): void
    {
        $headers = $this->headers([self::CURRENT]);
        $headers['webhook-timestamp'] = $timestamp;

        self::assertSame(RejectionReason::TimestampOutOfTolerance, $this->verifyHeaders($headers, [self::CURRENT])->reason);
    }

    public function test_a_replay_with_a_new_timestamp_fails_because_the_timestamp_is_signed(): void
    {
        $headers = $this->headers([self::CURRENT], self::NOW - 3600);
        $headers['webhook-timestamp'] = (string) self::NOW;

        self::assertSame(RejectionReason::BadSignature, $this->verifyHeaders($headers, [self::CURRENT])->reason);
    }

    public function test_during_a_rotation_either_secret_is_accepted(): void
    {
        $oldOnly = $this->headers([self::OLD]);
        $both = $this->headers([self::CURRENT, self::OLD]);

        self::assertTrue($this->verifyHeaders($oldOnly, [self::CURRENT, self::OLD])->isVerified());
        self::assertTrue($this->verifyHeaders($both, [self::OLD])->isVerified());
        self::assertTrue($this->verifyHeaders($both, [self::CURRENT])->isVerified());
        self::assertFalse($this->verifyHeaders($oldOnly, [self::CURRENT])->isVerified());
    }

    public function test_a_receiver_without_a_matching_secret_rejects(): void
    {
        self::assertSame(RejectionReason::BadSignature, $this->verifyHeaders($this->headers([self::CURRENT]), [self::OLD])->reason);
        self::assertSame(RejectionReason::BadSignature, $this->verifyHeaders($this->headers([self::CURRENT]), [])->reason);
    }

    public function test_the_signed_entry_may_be_anywhere_in_the_header(): void
    {
        $good = explode(' ', $this->headers([self::CURRENT])['webhook-signature'])[0];

        foreach ([
            "v1,AAAA {$good}",
            "v2a,AAAA {$good}",
            "{$good} v1,AAAA",
            "  {$good}  ",
            "v1,AAAA v1,BBBB {$good}",
        ] as $header) {
            $headers = $this->headers([self::CURRENT]);
            $headers['webhook-signature'] = $header;

            self::assertTrue($this->verifyHeaders($headers, [self::CURRENT])->isVerified(), $header);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableSignatureHeaders(): array
    {
        $values = [
            'garbage' => 'garbage',
            'only the version' => 'v1,',
            'no version' => 'AAAA',
            'a version we do not check' => 'v2a,AAAA',
            'a comma only' => ',',
            'only spaces' => '   ',
            'a very long value' => 'v1,'.str_repeat('A', 100000),
            'many entries' => str_repeat('v1,AAAA ', 5000),
        ];

        return array_map(static fn (string $v): array => [$v], $values);
    }

    #[DataProvider('unusableSignatureHeaders')]
    public function test_a_bad_signature_header_is_rejected_without_an_exception(string $header): void
    {
        $headers = $this->headers([self::CURRENT]);
        $headers['webhook-signature'] = $header;

        $result = $this->verifyHeaders($headers, [self::CURRENT]);

        self::assertFalse($result->isVerified());
    }

    public function test_a_signature_of_an_unchecked_version_is_not_accepted_even_if_it_matches(): void
    {
        $value = substr(explode(' ', $this->headers([self::CURRENT])['webhook-signature'])[0], 3);
        $headers = $this->headers([self::CURRENT]);
        $headers['webhook-signature'] = "v2,{$value} v1a,{$value} V1,{$value}";

        self::assertFalse($this->verifyHeaders($headers, [self::CURRENT])->isVerified());
    }

    public function test_the_value_must_match_completely(): void
    {
        $value = substr(explode(' ', $this->headers([self::CURRENT])['webhook-signature'])[0], 3);

        foreach ([substr($value, 0, -1), $value.'A', substr($value, 0, -2), '', strtolower($value), rtrim($value, '=')] as $changed) {
            $headers = $this->headers([self::CURRENT]);
            $headers['webhook-signature'] = "v1,{$changed}";

            self::assertFalse($this->verifyHeaders($headers, [self::CURRENT])->isVerified(), $changed);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badIds(): array
    {
        $values = ['a dot' => 'msg.1', 'a space' => 'msg 1', 'a newline' => "msg\n1", 'too long' => str_repeat('a', 256), 'non-ASCII' => "msg_\u{e9}"];

        return array_map(static fn (string $v): array => [$v], $values);
    }

    #[DataProvider('badIds')]
    public function test_an_id_that_could_blur_the_signed_text_is_rejected_even_when_signed(string $id): void
    {
        $headers = $this->headers([self::CURRENT], self::NOW, $id);

        self::assertSame(RejectionReason::Malformed, $this->verifyHeaders($headers, [self::CURRENT])->reason);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableSecrets(): array
    {
        $values = [
            'no prefix' => 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=',
            'a short key' => 'whsec_'.base64_encode(str_repeat('a', 23)),
            'a long key' => 'whsec_'.base64_encode(str_repeat('a', 65)),
            'not base64' => 'whsec_!!!',
            'only the prefix' => 'whsec_',
            'another provider format' => 'other_provider_0123456789abcdef',
        ];

        return array_map(static fn (string $v): array => [$v], $values);
    }

    /** A secret this scheme cannot use is skipped, and cannot make an unsigned request pass. */
    #[DataProvider('unusableSecrets')]
    public function test_a_secret_that_is_not_usable_never_verifies(string $secret): void
    {
        $headers = ['webhook-id' => 'msg_1', 'webhook-timestamp' => (string) self::NOW, 'webhook-signature' => 'v1,'.base64_encode(hash_hmac('sha256', 'msg_1.'.self::NOW.'.'.self::BODY, '', true))];

        self::assertFalse($this->verifyHeaders($headers, [$secret])->isVerified());
        // ... and the next, usable one still works.
        self::assertTrue($this->verifyHeaders($this->headers([self::CURRENT]), [$secret, self::CURRENT])->isVerified());
    }

    public function test_the_secret_as_bytes_is_the_key_and_not_the_text(): void
    {
        $text = base64_encode(hash_hmac('sha256', 'msg_1.'.self::NOW.'.'.self::BODY, self::CURRENT, true));
        $headers = ['webhook-id' => 'msg_1', 'webhook-timestamp' => (string) self::NOW, 'webhook-signature' => "v1,{$text}"];

        self::assertFalse($this->verifyHeaders($headers, [self::CURRENT])->isVerified());
    }

    public function test_the_raw_bytes_are_verified(): void
    {
        $headers = $this->headers([self::CURRENT]);

        foreach ([self::BODY.' ', ' '.self::BODY, '{"type": "x"}', "{\"type\":\"x\"}\n", ''] as $body) {
            self::assertFalse($this->verifyHeaders($headers, [self::CURRENT], $body)->isVerified(), $body);
        }
    }

    public function test_a_different_source_does_not_matter_to_the_check(): void
    {
        $result = (new StandardWebhooksVerifier(new SettableClock(self::NOW), 300))->verify(
            $this->request($this->headers([self::CURRENT]), self::BODY),
            new SourceDefinition('another'),
            new InboundSecrets(new InboundSecret(self::CURRENT)),
        );

        self::assertTrue($result->isVerified());
    }

    /**
     * @param  non-empty-list<string>  $secrets
     * @return array<string, string>
     */
    private function headers(array $secrets, int $timestamp = self::NOW, string $id = 'msg_1'): array
    {
        return [
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $timestamp,
            ...(new HmacSha256Signer)->sign($id, $timestamp, self::BODY, array_map(static fn (string $s): SigningSecret => new SigningSecret($s), $secrets))->headers,
        ];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $secrets
     */
    private function verifyHeaders(array $headers, array $secrets, string $body = self::BODY): VerificationResult
    {
        return (new StandardWebhooksVerifier(new SettableClock(self::NOW), 300))->verify(
            $this->request($headers, $body),
            new SourceDefinition('x'),
            new InboundSecrets(...array_map(static fn (string $s): InboundSecret => new InboundSecret($s), $secrets)),
        );
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function request(array $headers, string $body): InboundRequest
    {
        return new InboundRequest('example.test', '/webhooks/x', [], $headers, $body);
    }
}
