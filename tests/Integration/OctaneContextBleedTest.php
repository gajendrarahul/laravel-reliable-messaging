<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContext;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContextStack;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordedMessage;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TenantContextMissing;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;
use Gajendrarahul\ReliableMessaging\Tests\Support\HeaderTenantResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Octane keeps one application for many requests and forgets only what is scoped.
 * Two requests for different tenants go through the same application here; nothing
 * of the first may be seen by the second.
 */
final class OctaneContextBleedTest extends RecordingTestCase
{
    private function sharedByHeader(string $server): Connection
    {
        config()->set('reliable-messaging.tenancy.mode', 'shared');
        config()->set('reliable-messaging.tenancy.resolvers.context', HeaderTenantResolver::class);
        config()->set('reliable-messaging.tenancy.resolvers.connection', HeaderTenantResolver::class);
        $db = $this->recordingDatabase($server);
        Route::middleware('messaging.correlation')->post('/orders', function (Request $request): array {
            $recorded = Messaging::transaction(static fn (): RecordedMessage => Messaging::record(new SampleEvent));
            self::assertInstanceOf(RecordedMessage::class, $recorded);

            return ['tenant' => $recorded->tenantId, 'message' => $recorded->messageId, 'correlation' => Messaging::context()->correlationId];
        });

        return $db;
    }

    /** What Octane does after a request. */
    private function endOfRequest(): void
    {
        $this->application()->forgetScopedInstances();
    }

    #[DataProvider('engines')]
    public function test_two_requests_for_different_tenants_in_one_application_do_not_share_anything(string $server): void
    {
        $db = $this->sharedByHeader($server);

        $first = $this->postJson('/orders', [], ['X-Tenant' => 'acme']);
        $this->endOfRequest();
        $second = $this->postJson('/orders', [], ['X-Tenant' => 'globex']);
        $this->endOfRequest();

        $first->assertOk();
        $second->assertOk();
        self::assertSame('acme', $first->json('tenant'));
        self::assertSame('globex', $second->json('tenant'));
        self::assertNotSame($first->json('correlation'), $second->json('correlation'));
        self::assertSame($first->headers->get('X-Correlation-Id'), $first->json('correlation'));
        self::assertSame(
            ['acme' => 1, 'globex' => 1],
            $db->table('outbox_messages')->selectRaw('tenant_id, COUNT(*) AS n')->groupBy('tenant_id')->orderBy('tenant_id')->pluck('n', 'tenant_id')->map(static fn (mixed $n): int => is_numeric($n) ? (int) $n : -1)->all(),
        );
        self::assertSame($first->json('correlation'), $db->table('outbox_messages')->where('tenant_id', 'acme')->value('correlation_id'));
        self::assertSame($second->json('correlation'), $db->table('outbox_messages')->where('tenant_id', 'globex')->value('correlation_id'));
    }

    #[DataProvider('engines')]
    public function test_a_request_that_names_no_tenant_after_one_that_did_is_refused_not_given_the_old_tenant(string $server): void
    {
        $db = $this->sharedByHeader($server);

        $this->postJson('/orders', [], ['X-Tenant' => 'acme'])->assertOk();
        $this->endOfRequest();
        $this->withoutExceptionHandling();

        try {
            $this->postJson('/orders');
            self::fail('Expected TenantContextMissing.');
        } catch (TenantContextMissing) {
        }

        self::assertSame(1, $db->table('outbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_a_request_that_fails_leaves_no_context_behind(string $server): void
    {
        $this->sharedByHeader($server);
        Route::middleware('messaging.correlation')->get('/boom', static function (): never {
            throw new \RuntimeException('handler failed');
        });
        $this->withoutExceptionHandling();

        try {
            $this->get('/boom', ['X-Tenant' => 'acme']);
            self::fail('Expected the handler to fail.');
        } catch (\RuntimeException) {
        }

        self::assertNull($this->application()->make(MessageContextStack::class)->current());
    }

    public function test_the_context_stack_does_not_leak_into_the_next_request_even_if_it_is_not_reset(): void
    {
        $stack = $this->application()->make(MessageContextStack::class);

        $stack->run(new MessageContext('one'), static fn (): null => null);

        self::assertNull($stack->current());
    }
}
