<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\IdempotencyStrategy;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\TenantFrom;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ValueFrom;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A source is read from configuration once; what is wrong with it stops the boot and names the key. */
final class SourceDefinitionValidationTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'verifier' => 'standard_webhooks_v1',
            'idempotency' => ['strategy' => 'header', 'header' => 'Webhook-Id'],
        ];
    }

    public function test_the_example_of_the_documentation_is_read(): void
    {
        $source = SourceDefinition::fromConfig('stripe', [
            'verifier' => 'standard_webhooks_v1',
            'secrets' => ['whsec_x'],
            'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id'],
            'event_type' => ['from' => 'payload_path', 'path' => 'type'],
            'tenant' => 'route',
            'max_attempts' => 12,
            'store_headers' => ['user-agent', 'webhook-id', 'webhook-timestamp', 'content-type'],
        ], 7);

        self::assertSame('stripe', $source->name);
        self::assertSame('standard_webhooks_v1', $source->verifier);
        self::assertSame(IdempotencyStrategy::Header, $source->idempotency);
        self::assertSame('webhook-id', $source->idempotencyWhere);
        self::assertSame(ValueFrom::PayloadPath, $source->eventType?->from);
        self::assertSame('type', $source->eventType->where);
        self::assertSame(TenantFrom::Route, $source->tenantFrom);
        self::assertSame(12, $source->maxAttempts);
        self::assertSame(['user-agent', 'webhook-id', 'webhook-timestamp', 'content-type'], $source->storeHeaders);
    }

    public function test_header_names_are_lowercased_and_defaults_apply(): void
    {
        $source = SourceDefinition::fromConfig('s', self::valid(), 9);

        self::assertSame('webhook-id', $source->idempotencyWhere);
        self::assertSame(9, $source->maxAttempts, 'the top-level inbox.max_attempts is the default');
        self::assertNull($source->eventType);
        self::assertSame(['content-type', 'user-agent'], $source->storeHeaders);
    }

    public function test_a_fixed_tenant_and_a_host_tenant_are_read(): void
    {
        $fixed = SourceDefinition::fromConfig('s', [...self::valid(), 'tenant' => 'fixed:acme'], 5);
        $host = SourceDefinition::fromConfig('s', [...self::valid(), 'tenant' => 'host'], 5);

        self::assertSame([TenantFrom::Fixed, 'acme'], [$fixed->tenantFrom, $fixed->fixedTenant]);
        self::assertSame([TenantFrom::Host, null], [$host->tenantFrom, $host->fixedTenant]);
    }

    public function test_body_hash_and_payload_path_are_only_read_when_named(): void
    {
        $hash = SourceDefinition::fromConfig('s', [...self::valid(), 'idempotency' => ['strategy' => 'body_hash']], 5);
        $path = SourceDefinition::fromConfig('s', [...self::valid(), 'idempotency' => ['strategy' => 'payload_path', 'path' => 'data.object.id']], 5);

        self::assertSame(IdempotencyStrategy::BodyHash, $hash->idempotency);
        self::assertSame([IdempotencyStrategy::PayloadPath, 'data.object.id'], [$path->idempotency, $path->idempotencyWhere]);
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function invalid(): array
    {
        $valid = self::valid();

        return [
            'not an array' => ['s', 'standard_webhooks_v1', 'inbox.sources.s'],
            'no verifier' => ['s', ['idempotency' => $valid['idempotency']], 'inbox.sources.s.verifier'],
            'an empty verifier' => ['s', [...$valid, 'verifier' => ' '], 'inbox.sources.s.verifier'],
            'verification switched off' => ['s', [...$valid, 'verifier' => false], 'inbox.sources.s.verifier'],
            'no idempotency' => ['s', ['verifier' => 'standard_webhooks_v1'], 'inbox.sources.s.idempotency'],
            'an unknown strategy' => ['s', [...$valid, 'idempotency' => ['strategy' => 'random']], 'inbox.sources.s.idempotency.strategy'],
            'a header strategy without a header' => ['s', [...$valid, 'idempotency' => ['strategy' => 'header']], 'inbox.sources.s.idempotency.header'],
            'a bad header' => ['s', [...$valid, 'idempotency' => ['strategy' => 'header', 'header' => "x id\n"]], 'inbox.sources.s.idempotency.header'],
            'a path strategy without a path' => ['s', [...$valid, 'idempotency' => ['strategy' => 'payload_path']], 'inbox.sources.s.idempotency.path'],
            'a path with an empty part' => ['s', [...$valid, 'idempotency' => ['strategy' => 'payload_path', 'path' => 'a..b']], 'inbox.sources.s.idempotency.path'],
            'an event type of the wrong shape' => ['s', [...$valid, 'event_type' => 'type'], 'inbox.sources.s.event_type'],
            'an unknown event type origin' => ['s', [...$valid, 'event_type' => ['from' => 'cookie', 'name' => 'x']], 'inbox.sources.s.event_type'],
            'a tenant that is not a rule' => ['s', [...$valid, 'tenant' => 'body'], 'inbox.sources.s.tenant'],
            'a fixed tenant with a bad id' => ['s', [...$valid, 'tenant' => 'fixed:a b'], 'inbox.sources.s.tenant'],
            'sharing as text' => ['s', [...$valid, 'secrets_shared_by_tenants' => 'yes'], 'inbox.sources.s.secrets_shared_by_tenants'],
            'no attempts' => ['s', [...$valid, 'max_attempts' => 0], 'inbox.sources.s.max_attempts'],
            'too many attempts' => ['s', [...$valid, 'max_attempts' => 51], 'inbox.sources.s.max_attempts'],
            'attempts as text' => ['s', [...$valid, 'max_attempts' => '12'], 'inbox.sources.s.max_attempts'],
            'headers that are not a list' => ['s', [...$valid, 'store_headers' => 'content-type'], 'inbox.sources.s.store_headers'],
            'a header that is not a name' => ['s', [...$valid, 'store_headers' => ['content type']], 'inbox.sources.s.store_headers'],
            'a name with a slash' => ['a/b', $valid, 'inbox.sources.a/b'],
            'a name that is too long' => [str_repeat('a', 101), $valid, 'inbox.sources.'],
            'an empty name' => ['', $valid, 'inbox.sources.'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_what_is_wrong_stops_the_boot_and_names_the_key(string $name, mixed $config, string $key): void
    {
        try {
            SourceDefinition::fromConfig($name, $config, 12);
            self::fail('Expected InvalidConfiguration.');
        } catch (InvalidConfiguration $e) {
            self::assertStringContainsString($key, $e->getMessage());
        }
    }

    public function test_there_is_no_way_to_turn_verification_off(): void
    {
        foreach ([null, false, '', 'none', ['none']] as $verifier) {
            try {
                $source = SourceDefinition::fromConfig('s', [...self::valid(), 'verifier' => $verifier], 5);
                // "none" is only a class name that will not exist: the container check refuses it.
                self::assertSame('none', $source->verifier);
            } catch (InvalidConfiguration $e) {
                self::assertStringContainsString('verifier', $e->getMessage());
            }
        }
    }
}
