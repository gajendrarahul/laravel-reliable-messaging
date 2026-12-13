<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointChanges;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidEndpointConfiguration;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** docs/security/ssrf-protection.md, "Validation at save time": early feedback through the same checks as sending. */
final class EndpointSaveValidationTest extends EndpointTestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function internalUrls(): array
    {
        $urls = [
            'a name that resolves to a private address' => 'https://internal.example.test/hook',
            'loopback' => 'https://127.0.0.1/hook',
            'IPv6 loopback' => 'https://[::1]/hook',
            'mapped loopback' => 'https://[::ffff:127.0.0.1]/hook',
            'the metadata address' => 'https://169.254.169.254/latest/meta-data',
            'localhost' => 'https://localhost/hook',
            'a decimal address' => 'https://2130706433/hook',
        ];

        $cases = [];

        foreach (TestServers::cases() as [$server]) {
            foreach ($urls as $name => $url) {
                $cases[($server === '' ? 'no server' : $server).": {$name}"] = [$server, $url];
            }
        }

        return $cases;
    }

    #[DataProvider('internalUrls')]
    public function test_a_url_that_goes_to_an_internal_address_is_not_saved(string $server, string $url): void
    {
        $this->recordingDatabase($server);
        $this->dns->answer('internal.example.test', '10.0.0.7');

        try {
            $this->endpoints()->create($this->tenant(), new EndpointDefinition('erp', $url, ['*']), 'user:1');
            self::fail('The endpoint was saved.');
        } catch (InvalidEndpointConfiguration $e) {
            self::assertSame('url', $e->field);
            // The URL may hold a token, so it is not repeated.
            self::assertStringNotContainsString($url, $e->getMessage());
        }
    }

    #[DataProvider('engines')]
    public function test_a_failed_save_leaves_nothing_behind(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $this->dns->answer('internal.example.test', '10.0.0.7');

        try {
            $this->endpoints()->create($this->tenant(), new EndpointDefinition('erp', 'https://internal.example.test/', ['*']), 'user:1');
        } catch (InvalidEndpointConfiguration) {
            // expected
        }

        self::assertSame(0, $db->table('webhook_endpoints')->count());
        self::assertSame(0, $db->table('messaging_audit_log')->count());
    }

    #[DataProvider('engines')]
    public function test_a_public_name_is_saved(string $server): void
    {
        $this->recordingDatabase($server);
        $this->dns->answer('api.example.test', '93.184.216.34');

        $created = $this->endpoints()->create($this->tenant(), new EndpointDefinition('erp', 'https://api.example.test/hook', ['*']), 'user:1');

        self::assertSame('https://api.example.test/hook', $created->endpoint->url);
    }

    /** A name that has no address yet, or a name server that is down, is not a reason to refuse. The check at send time decides. */
    #[DataProvider('engines')]
    public function test_a_name_that_does_not_resolve_now_is_still_saved(string $server): void
    {
        $this->recordingDatabase($server);
        $this->dns->answer('later.example.test')->fail('down.example.test');

        $this->endpoints()->create($this->tenant(), new EndpointDefinition('a', 'https://later.example.test/', ['*']), 'user:1');
        $this->endpoints()->create($this->tenant(), new EndpointDefinition('b', 'https://down.example.test/', ['*']), 'user:1');

        $this->addToAssertionCount(1);
    }

    #[DataProvider('engines')]
    public function test_an_allowed_range_makes_an_internal_receiver_possible(string $server): void
    {
        $this->recordingDatabase($server);
        config()->set('reliable-messaging.security.allowed_cidrs', ['10.20.0.0/16']);
        $this->dns->answer('erp.internal.test', '10.20.0.5')->answer('other.internal.test', '10.21.0.5');

        $this->endpoints()->create($this->tenant(), new EndpointDefinition('a', 'https://erp.internal.test/', ['*']), 'user:1');

        $this->expectException(InvalidEndpointConfiguration::class);

        $this->endpoints()->create($this->tenant(), new EndpointDefinition('b', 'https://other.internal.test/', ['*']), 'user:1');
    }

    #[DataProvider('engines')]
    public function test_an_update_to_an_internal_url_is_refused_and_changes_nothing(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $created = $this->createEndpoint();
        $this->dns->answer('internal.example.test', '192.168.1.5');

        try {
            $this->endpoints()->update($this->tenant(), $created->id, EndpointChanges::none()->withUrl('https://internal.example.test/'), 'user:2');
            self::fail('The endpoint was changed.');
        } catch (InvalidEndpointConfiguration $e) {
            self::assertSame('url', $e->field);
        }

        self::assertSame('https://example.test/hook', $db->table('webhook_endpoints')->value('url'));
    }

    #[DataProvider('engines')]
    public function test_an_update_that_leaves_the_url_alone_does_not_resolve_anything(string $server): void
    {
        $this->recordingDatabase($server);
        $created = $this->createEndpoint();
        $lookups = 0;
        $this->application()->instance(DnsResolver::class, new class($lookups) implements DnsResolver
        {
            public function __construct(public int &$lookups) {}

            public function resolve(string $host): array
            {
                $this->lookups++;

                return ['93.184.216.34'];
            }
        });

        $this->endpoints()->disable($this->tenant(), $created->id, 'user:2');
        $this->endpoints()->rotateSecret($this->tenant(), $created->id, 'user:2');

        self::assertSame(0, $lookups);
    }

    /** No lookup may hold a database transaction open: a slow name server would hold locks. */
    #[DataProvider('engines')]
    public function test_names_are_resolved_outside_any_transaction(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $created = $this->createEndpoint();
        $levels = [];
        $this->application()->instance(DnsResolver::class, new class($db, $levels) implements DnsResolver
        {
            /** @param  list<int>  $levels */
            public function __construct(private readonly Connection $db, public array &$levels) {}

            public function resolve(string $host): array
            {
                $this->levels[] = $this->db->transactionLevel();

                return ['93.184.216.34'];
            }
        });

        $this->endpoints()->create($this->tenant(), new EndpointDefinition('second', 'https://second.example.test/', ['*']), 'user:1');
        $this->endpoints()->update($this->tenant(), $created->id, EndpointChanges::none()->withUrl('https://third.example.test/'), 'user:1');

        self::assertSame([0, 0], $levels);
    }
}
