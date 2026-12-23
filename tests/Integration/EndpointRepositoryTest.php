<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\EndpointRepository;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidEndpointConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class EndpointRepositoryTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_an_endpoint_is_read_back_as_written(string $server): void
    {
        $this->freshDatabase($server);
        $id = $this->add(new EndpointDefinition('erp', 'https://example.test/hook', ['order.*', 'invoice.paid'], 10, 3, 4));

        $view = $this->repository()->find($this->tenant(), $id);

        self::assertNotNull($view);
        self::assertSame('erp', $view->name);
        self::assertSame('https://example.test/hook', $view->url);
        self::assertSame(['order.*', 'invoice.paid'], $view->eventTypes);
        self::assertSame([10, 3, 4], [$view->timeoutSeconds, $view->connectTimeoutSeconds, $view->maxAttempts]);
        self::assertTrue($view->enabled);
        self::assertFalse($view->allowInsecureHttp);
        self::assertSame(1, $view->configVersion);
        self::assertSame(1, $view->secretVersion);
        self::assertNull($view->archivedAt);
        self::assertNull($view->previousSecretExpiresAt);
        self::assertEqualsWithDelta(time(), $view->createdAt->getTimestamp(), 60);
    }

    #[DataProvider('engines')]
    public function test_every_write_raises_the_config_version(string $server): void
    {
        $this->freshDatabase($server);
        $id = $this->add(new EndpointDefinition('erp', 'https://example.test', ['*']));
        $repository = $this->repository();

        $repository->update($this->tenant(), $id, new EndpointDefinition('erp', 'https://other.test', ['*'], enabled: false));
        $repository->replaceSecret($this->tenant(), $id, 'second', 3600);
        $repository->archive($this->tenant(), $id);

        $view = $repository->find($this->tenant(), $id);
        self::assertNotNull($view);
        self::assertSame(4, $view->configVersion);
        self::assertSame(2, $view->secretVersion);
        self::assertSame('https://other.test', $view->url);
        self::assertFalse($view->enabled);
        self::assertNotNull($view->archivedAt);
    }

    #[DataProvider('engines')]
    public function test_a_replaced_secret_is_kept_for_the_overlap(string $server): void
    {
        $db = $this->freshDatabase($server);
        $id = $this->add(new EndpointDefinition('erp', 'https://example.test', ['*']));

        $this->repository()->replaceSecret($this->tenant(), $id, 'second', 3600);

        $row = (array) $db->table('webhook_endpoints')->first();
        self::assertSame('second', $row['secret_encrypted']);
        self::assertSame('first', $row['previous_secret_encrypted']);
        $expires = $this->repository()->find($this->tenant(), $id)?->previousSecretExpiresAt;
        self::assertNotNull($expires);
        self::assertEqualsWithDelta(time() + 3600, $expires->getTimestamp(), 60);
    }

    #[DataProvider('engines')]
    public function test_archived_endpoints_leave_the_lists_but_disabled_ones_stay(string $server): void
    {
        $this->freshDatabase($server);
        $disabled = $this->add(new EndpointDefinition('b-disabled', 'https://example.test', ['*'], enabled: false));
        $archived = $this->add(new EndpointDefinition('a-archived', 'https://example.test', ['*']));
        $repository = $this->repository();
        $repository->archive($this->tenant(), $archived);

        $listed = $repository->all($this->tenant(), false);
        $everything = $repository->all($this->tenant(), true);
        $subscriptions = $repository->subscriptions($this->tenant());

        self::assertSame(['b-disabled'], array_column($listed, 'name'));
        self::assertSame(['a-archived', 'b-disabled'], array_column($everything, 'name'));
        self::assertCount(1, $subscriptions);
        self::assertSame($disabled->value, $subscriptions[0]->endpointId->value);
    }

    #[DataProvider('engines')]
    public function test_another_tenant_cannot_see_or_change_an_endpoint(string $server): void
    {
        $this->freshDatabase($server);
        $id = $this->add(new EndpointDefinition('erp', 'https://example.test', ['*']));
        $other = $this->tenant('other');
        $repository = $this->repository();

        $repository->update($other, $id, new EndpointDefinition('stolen', 'https://attacker.test', ['*']));
        $repository->replaceSecret($other, $id, 'attacker', 0);
        $repository->archive($other, $id);

        self::assertNull($repository->find($other, $id));
        self::assertNull($repository->signingSecret($other, $id));
        self::assertSame('first', $repository->signingSecret($this->tenant(), $id)?->ciphertext);
        self::assertSame([], $repository->all($other, true));
        self::assertSame([], $repository->subscriptions($other));
        $view = $repository->find($this->tenant(), $id);
        self::assertSame(['erp', 1, null], [$view?->name, $view?->configVersion, $view?->archivedAt]);
    }

    #[DataProvider('engines')]
    public function test_a_taken_name_is_refused_on_create_and_rename(string $server): void
    {
        $this->freshDatabase($server);
        $this->add(new EndpointDefinition('erp', 'https://example.test', ['*']));
        $second = $this->add(new EndpointDefinition('crm', 'https://example.test', ['*']));

        $attempts = [
            fn () => $this->add(new EndpointDefinition('erp', 'https://example.test', ['*'])),
            fn () => $this->repository()->update($this->tenant(), $second, new EndpointDefinition('erp', 'https://example.test', ['*'])),
        ];

        foreach ($attempts as $attempt) {
            try {
                $attempt();
                self::fail('Expected the name to be refused.');
            } catch (InvalidEndpointConfiguration $e) {
                self::assertSame('name', $e->field);
            }
        }
    }

    private function add(EndpointDefinition $endpoint, string $tenant = 'default'): EndpointId
    {
        $id = new EndpointId(Uuid::uuid7()->toString());
        $this->repository()->insert($this->tenant($tenant), $id, $endpoint, 'first');

        return $id;
    }

    private function repository(): EndpointRepository
    {
        return $this->application()->make(EndpointRepository::class);
    }

    private function tenant(string $id = 'default'): TenantContext
    {
        return new TenantContext($id, 'lrm');
    }
}
