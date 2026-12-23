<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Contracts\InboundSignatureVerifier;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\UnhandledEventPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\VerificationResult;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\StandardWebhooksVerifier;
use Gajendrarahul\ReliableMessaging\Laravel\ConfigValidator;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\NoopProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The inbox settings: what is wrong stops the boot and names the key. */
final class ConfigValidatorInboxTest extends TestCase
{
    private const SOURCE = [
        'verifier' => 'standard_webhooks_v1',
        'secrets' => ['whsec_x'],
        'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id'],
    ];

    public function test_the_defaults_are_read(): void
    {
        $settings = (new ConfigValidator)->validate($this->config([]));

        self::assertTrue($settings->inboxRouteEnabled);
        self::assertSame('webhooks', $settings->inboxRoutePrefix);
        self::assertSame(['api'], $settings->inboxRouteMiddleware);
        self::assertFalse($settings->inboxTenantParameter);
        self::assertSame(1048576, $settings->inboxMaxBodyBytes);
        self::assertSame(300, $settings->inboxLeaseSeconds);
        self::assertSame(12, $settings->inboxMaxAttempts);
        self::assertSame(UnhandledEventPolicy::DeadLetter, $settings->unhandledEventPolicy);
        self::assertSame([], $settings->inboxSources);
        self::assertSame([], $settings->inboxProcessors);
        self::assertSame(30, $settings->retentionInboxProcessedDays);
    }

    public function test_the_lock_wait_follows_the_database_setting_unless_set(): void
    {
        $derived = (new ConfigValidator)->validate($this->config([]));
        $own = (new ConfigValidator)->validate($this->config(['mysql_lock_wait_timeout' => 120]));

        self::assertSame($derived->mysqlLockWaitTimeout, $derived->inboxMysqlLockWaitTimeout);
        self::assertSame(120, $own->inboxMysqlLockWaitTimeout);
    }

    /** What a scheme signs is known only to its verifier, so a host's own may use any header. */
    public function test_a_verifier_of_the_hosts_own_may_take_the_key_from_any_header(): void
    {
        $verifier = new class implements InboundSignatureVerifier
        {
            public function verify(InboundRequest $request, SourceDefinition $source, InboundSecrets $secrets): VerificationResult
            {
                return VerificationResult::verified();
            }

            public function method(): string
            {
                return 'own';
            }
        };
        $settings = (new ConfigValidator)->validate($this->config([
            'sources' => ['s' => [...self::SOURCE, 'verifier' => $verifier::class, 'idempotency' => ['strategy' => 'header', 'header' => 'X-Request-Id']]],
        ]));

        self::assertSame('x-request-id', $settings->inboxSources['s']->idempotencyWhere);
    }

    public function test_sources_and_processors_are_read(): void
    {
        $settings = (new ConfigValidator)->validate($this->config([
            'max_attempts' => 5,
            'sources' => ['stripe' => self::SOURCE, 'custom' => [...self::SOURCE, 'verifier' => StandardWebhooksVerifier::class, 'max_attempts' => 3]],
            'processors' => ['stripe' => ['invoice.paid' => NoopProcessor::class, '*' => NoopProcessor::class]],
        ]));

        self::assertSame(['stripe', 'custom'], array_keys($settings->inboxSources));
        self::assertSame(5, $settings->inboxSources['stripe']->maxAttempts);
        self::assertSame(3, $settings->inboxSources['custom']->maxAttempts);
        self::assertSame(['stripe' => ['invoice.paid' => NoopProcessor::class, '*' => NoopProcessor::class]], $settings->inboxProcessors);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): array
    {
        return [
            'no route flag' => [['route' => ['prefix' => 'w', 'middleware' => [], 'tenant_parameter' => false]], 'inbox.route.enabled'],
            'a prefix with a parameter' => [['route' => ['enabled' => true, 'prefix' => '{tenant}', 'middleware' => ['api'], 'tenant_parameter' => false]], 'inbox.route.prefix'],
            'a prefix with a slash at the end' => [['route' => ['enabled' => true, 'prefix' => 'hooks/', 'middleware' => ['api'], 'tenant_parameter' => false]], 'inbox.route.prefix'],
            'an empty prefix' => [['route' => ['enabled' => true, 'prefix' => '', 'middleware' => ['api'], 'tenant_parameter' => false]], 'inbox.route.prefix'],
            'middleware that is not a list' => [['route' => ['enabled' => true, 'prefix' => 'w', 'middleware' => 'api', 'tenant_parameter' => false]], 'inbox.route.middleware'],
            'a body limit of zero' => [['max_body_bytes' => 0], 'inbox.max_body_bytes'],
            'a body limit above the column' => [['max_body_bytes' => 16777216], 'inbox.max_body_bytes'],
            'a lease of zero' => [['lease_seconds' => 0], 'inbox.lease_seconds'],
            'no attempts' => [['max_attempts' => 0], 'inbox.max_attempts'],
            'too many attempts' => [['max_attempts' => 51], 'inbox.max_attempts'],
            'an unknown policy' => [['unhandled_event_policy' => 'ignore'], 'inbox.unhandled_event_policy'],
            'a lock wait of zero' => [['mysql_lock_wait_timeout' => 0], 'inbox.mysql_lock_wait_timeout'],
            'sources that are not an array' => [['sources' => 'stripe'], 'inbox.sources'],
            'a source without a verifier' => [['sources' => ['s' => ['idempotency' => self::SOURCE['idempotency']]]], 'inbox.sources.s.verifier'],
            'a verifier that is not a class' => [['sources' => ['s' => [...self::SOURCE, 'verifier' => 'none']]], 'inbox.sources.s.verifier'],
            'a verifier class of the wrong kind' => [['sources' => ['s' => [...self::SOURCE, 'verifier' => NoopProcessor::class]]], 'inbox.sources.s.verifier'],
            'secrets that are not a list of text' => [['sources' => ['s' => [...self::SOURCE, 'secrets' => [123]]]], 'inbox.sources.s.secrets'],
            'a key from a header that is not signed' => [['sources' => ['s' => [...self::SOURCE, 'idempotency' => ['strategy' => 'header', 'header' => 'x-request-id']]]], 'inbox.sources.s.idempotency.header'],
            'the same with the verifier named by its class' => [['sources' => ['s' => [...self::SOURCE, 'verifier' => StandardWebhooksVerifier::class, 'idempotency' => ['strategy' => 'header', 'header' => 'webhook-timestamp']]]], 'inbox.sources.s.idempotency.header'],
            'an empty secret' => [['sources' => ['s' => [...self::SOURCE, 'secrets' => ['']]]], 'inbox.sources.s.secrets'],
            'processors for a source that does not exist' => [['processors' => ['ghost' => ['*' => NoopProcessor::class]]], 'inbox.processors.ghost'],
            'a processor class that does not exist' => [['sources' => ['s' => self::SOURCE], 'processors' => ['s' => ['*' => 'App\\Nope']]], 'inbox.processors.s.*'],
            'a processor of the wrong kind' => [['sources' => ['s' => self::SOURCE], 'processors' => ['s' => ['a.b' => StandardWebhooksVerifier::class]]], 'inbox.processors.s.a.b'],
            'routes that are not an array' => [['sources' => ['s' => self::SOURCE], 'processors' => ['s' => NoopProcessor::class]], 'inbox.processors.s'],
        ];
    }

    /**
     * @param  array<string, mixed>  $inbox
     */
    #[DataProvider('invalid')]
    public function test_what_is_wrong_stops_the_boot_and_names_the_key(array $inbox, string $key): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage($key);

        (new ConfigValidator)->validate($this->config($inbox));
    }

    /**
     * @param  array<string, mixed>  $inbox
     * @return array<array-key, mixed>
     */
    private function config(array $inbox): array
    {
        $config = require dirname(__DIR__, 2).'/config/reliable-messaging.php';
        self::assertIsArray($config);
        self::assertIsArray($config['inbox']);
        $config['inbox'] = [...$config['inbox'], ...$inbox];

        return $config;
    }
}
