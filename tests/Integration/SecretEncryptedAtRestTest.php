<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class SecretEncryptedAtRestTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_secrets_are_stored_only_as_ciphertext(string $server): void
    {
        $db = $this->recordingDatabase($server);

        $created = $this->createEndpoint();
        $rotated = $this->endpoints()->rotateSecret($this->tenant(), $created->id, 'user:1', 3600);

        $row = (array) $db->table('webhook_endpoints')->first();
        self::assertSame($rotated->secret, $this->decrypt($row['secret_encrypted']));
        self::assertSame($created->secret, $this->decrypt($row['previous_secret_encrypted']));
        self::assertSame(2, $rotated->version);
        self::assertNotNull($rotated->previousExpiresAt);

        foreach ([$created->secret, $rotated->secret] as $secret) {
            $this->assertNowhereInTheDatabase($db, substr($secret, strlen('whsec_')));
        }
    }

    #[DataProvider('engines')]
    public function test_a_secret_supplied_by_the_host_is_used(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $own = 'whsec_'.base64_encode(str_repeat('h', 32));

        $created = $this->endpoints()->create(
            $this->tenant(),
            new EndpointDefinition('erp', 'https://example.test', ['*'], secret: new SigningSecret($own)),
            'user:1',
        );

        self::assertSame($own, $created->secret);
        self::assertSame($own, $this->decrypt($db->table('webhook_endpoints')->value('secret_encrypted')));
    }

    #[DataProvider('engines')]
    public function test_the_result_objects_do_not_leak_the_secret_when_dumped(string $server): void
    {
        $this->recordingDatabase($server);
        $created = $this->createEndpoint();
        $rotated = $this->endpoints()->rotateSecret($this->tenant(), $created->id, 'user:1');

        $dumped = print_r([$created, $rotated], true).var_export([$created, $rotated], true).json_encode([$created, $rotated]);

        self::assertStringNotContainsString($created->secret, $dumped);
        self::assertStringNotContainsString($rotated->secret, $dumped);
    }

    private function decrypt(mixed $ciphertext): string
    {
        self::assertIsString($ciphertext);

        return $this->application()->make(SecretCipher::class)->decrypt($ciphertext)->reveal();
    }

    private function assertNowhereInTheDatabase(Connection $db, string $needle): void
    {
        foreach (['webhook_endpoints', 'messaging_audit_log', 'outbox_circuit_breakers'] as $table) {
            self::assertStringNotContainsString($needle, (string) json_encode($db->table($table)->get()), $table);
        }
    }
}
