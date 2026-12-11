<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointChanges;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidEndpointConfiguration;
use Gajendrarahul\ReliableMessaging\Events\Endpoint\EndpointChanged;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingEventPublisher;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class EndpointCrudAuditTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_every_change_is_audited_versioned_and_announced(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $events = new RecordingEventPublisher;
        $this->application()->instance(EventPublisher::class, $events);

        $created = $this->createEndpoint();
        $manager = $this->endpoints();
        $manager->update($this->tenant(), $created->id, EndpointChanges::none()->withUrl('https://new.example.test'), 'user:2');
        $manager->disable($this->tenant(), $created->id, 'user:3');
        $manager->enable($this->tenant(), $created->id, 'user:4');
        $manager->rotateSecret($this->tenant(), $created->id, 'user:5');
        $manager->archive($this->tenant(), $created->id, 'user:6', 'customer left');

        self::assertSame(
            [
                ['endpoint.created', 'user:1'],
                ['endpoint.updated', 'user:2'],
                ['endpoint.updated', 'user:3'],
                ['endpoint.updated', 'user:4'],
                ['endpoint.secret_rotated', 'user:5'],
                ['endpoint.archived', 'user:6'],
            ],
            $this->audit($db),
        );

        $changes = [];
        foreach ($events->published as $event) {
            self::assertInstanceOf(EndpointChanged::class, $event);
            self::assertSame($created->id->value, $event->endpointId);
            $changes[] = [$event->change, $event->configVersion];
        }
        self::assertSame(
            [['created', 1], ['updated', 2], ['disabled', 3], ['enabled', 4], ['secret_rotated', 5], ['archived', 6]],
            $changes,
        );

        $context = $db->table('messaging_audit_log')->orderBy('id')->skip(1)->take(1)->value('context');
        self::assertIsString($context);
        self::assertSame(['previous' => ['url' => 'https://example.test/hook']], json_decode($context, true));
    }

    #[DataProvider('engines')]
    public function test_find_and_list_return_the_endpoint_without_any_secret(string $server): void
    {
        $this->recordingDatabase($server);
        $created = $this->createEndpoint();

        $found = $this->endpoints()->find($this->tenant(), $created->id);
        $listed = Messaging::endpoints()->list($this->tenant());

        self::assertSame('erp', $found?->name);
        self::assertCount(1, $listed);
        self::assertStringNotContainsString($created->secret, print_r([$found, $listed], true));
        self::assertNull($this->endpoints()->find($this->tenant('other'), $created->id));
    }

    #[DataProvider('engines')]
    public function test_a_rejected_change_writes_nothing(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $created = $this->createEndpoint();

        $attempts = [
            'bad url' => fn () => $this->endpoints()->update($this->tenant(), $created->id, EndpointChanges::none()->withUrl('http://example.test'), 'user:1'),
            'blank actor' => fn () => $this->endpoints()->disable($this->tenant(), $created->id, ' '),
            'blank reason' => fn () => $this->endpoints()->archive($this->tenant(), $created->id, 'user:1', ''),
            'negative overlap' => fn () => $this->endpoints()->rotateSecret($this->tenant(), $created->id, 'user:1', -1),
            'unknown id' => fn () => $this->endpoints()->enable($this->tenant(), new EndpointId(Uuid::uuid7()->toString()), 'user:1'),
            'another tenant' => fn () => $this->endpoints()->archive($this->tenant('other'), $created->id, 'user:1', 'x'),
        ];

        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                self::fail("Expected {$name} to be refused.");
            } catch (InvalidEndpointConfiguration) {
            }
        }

        self::assertCount(1, $this->audit($db));
        self::assertSame(1, $this->endpoints()->find($this->tenant(), $created->id)?->configVersion);
    }

    #[DataProvider('engines')]
    public function test_an_archived_endpoint_cannot_change_again(string $server): void
    {
        $this->recordingDatabase($server);
        $created = $this->createEndpoint();
        $this->endpoints()->archive($this->tenant(), $created->id, 'user:1', 'gone');

        $this->expectException(InvalidEndpointConfiguration::class);

        $this->endpoints()->enable($this->tenant(), $created->id, 'user:1');
    }

    /**
     * @return list<array{mixed, mixed}>
     */
    private function audit(Connection $db): array
    {
        return array_values(array_map(
            static fn (object $row): array => [((array) $row)['action'], ((array) $row)['actor']],
            $db->table('messaging_audit_log')->orderBy('id')->get()->all(),
        ));
    }
}
