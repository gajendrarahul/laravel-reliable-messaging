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

/**
 * The vectors of tests/Fixtures/standard-webhooks-vectors.json: inputs from the
 * Standard Webhooks specification and its reference tests (the header of the file
 * says where from and what was computed independently).
 */
final class StandardWebhooksVectorsTest extends TestCase
{
    /**
     * @return array<string, array{string, string, int, string, string}>
     */
    public static function vectors(): array
    {
        $cases = [];

        foreach (self::fixture()['vectors'] as $vector) {
            $cases[$vector['name']] = [$vector['secret'], $vector['id'], $vector['timestamp'], $vector['body'], $vector['signature']];
        }

        return $cases;
    }

    public function test_the_fixture_names_its_source(): void
    {
        $file = self::fixture();

        self::assertStringStartsWith('https://github.com/standard-webhooks/standard-webhooks/', $file['source']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', $file['commit']);
        self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}\z/', $file['retrieved']);
        self::assertGreaterThanOrEqual(8, count($file['vectors']));
    }

    /**
     * @return array{source: string, commit: string, retrieved: string, vectors: list<array{name: string, secret: string, id: string, timestamp: int, body: string, signature: string}>}
     */
    private static function fixture(): array
    {
        $file = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/standard-webhooks-vectors.json'), true, flags: JSON_THROW_ON_ERROR);
        $vectors = [];

        if (! is_array($file) || ! is_string($file['source'] ?? null) || ! is_string($file['commit'] ?? null) || ! is_string($file['retrieved'] ?? null) || ! is_array($file['vectors'] ?? null)) {
            throw new \UnexpectedValueException('The vectors fixture has the wrong shape.');
        }

        foreach ($file['vectors'] as $vector) {
            if (! is_array($vector) || ! is_string($vector['name'] ?? null) || ! is_string($vector['secret'] ?? null) || ! is_string($vector['id'] ?? null)
                || ! is_int($vector['timestamp'] ?? null) || ! is_string($vector['body'] ?? null) || ! is_string($vector['signature'] ?? null)) {
                throw new \UnexpectedValueException('A vector has the wrong shape.');
            }

            $vectors[] = ['name' => $vector['name'], 'secret' => $vector['secret'], 'id' => $vector['id'], 'timestamp' => $vector['timestamp'], 'body' => $vector['body'], 'signature' => $vector['signature']];
        }

        return ['source' => $file['source'], 'commit' => $file['commit'], 'retrieved' => $file['retrieved'], 'vectors' => $vectors];
    }

    #[DataProvider('vectors')]
    public function test_the_signer_produces_the_vector(string $secret, string $id, int $timestamp, string $body, string $signature): void
    {
        $headers = (new HmacSha256Signer)->sign($id, $timestamp, $body, [new SigningSecret($secret)])->headers;

        self::assertSame(['webhook-signature' => $signature], $headers);
    }

    #[DataProvider('vectors')]
    public function test_the_verifier_accepts_the_vector(string $secret, string $id, int $timestamp, string $body, string $signature): void
    {
        $result = $this->verify($secret, $id, (string) $timestamp, $body, $signature, $timestamp);

        self::assertTrue($result->isVerified());
        self::assertSame($id, $result->externalId);
        self::assertSame($timestamp, $result->signedAt?->getTimestamp());
    }

    #[DataProvider('vectors')]
    public function test_the_verifier_rejects_a_changed_vector(string $secret, string $id, int $timestamp, string $body, string $signature): void
    {
        $other = base64_encode(random_bytes(32));

        foreach ([
            'body' => [$secret, $id, (string) $timestamp, $body.' '],
            'id' => [$secret, $id.'x', (string) $timestamp, $body],
            'timestamp' => [$secret, $id, (string) ($timestamp + 1), $body],
            'secret' => ['whsec_'.$other, $id, (string) $timestamp, $body],
        ] as $what => [$s, $i, $t, $b]) {
            $result = $this->verify($s, $i, $t, $b, $signature, (int) $t);

            self::assertFalse($result->isVerified(), $what);
            self::assertSame(RejectionReason::BadSignature, $result->reason, $what);
        }
    }

    private function verify(string $secret, string $id, string $timestamp, string $body, string $signature, int $now): VerificationResult
    {
        return (new StandardWebhooksVerifier(new SettableClock($now), 300))->verify(
            new InboundRequest('example.test', '/webhooks/x', [], ['webhook-id' => $id, 'webhook-timestamp' => $timestamp, 'webhook-signature' => $signature], $body),
            new SourceDefinition('x'),
            new InboundSecrets(new InboundSecret($secret)),
        );
    }
}
