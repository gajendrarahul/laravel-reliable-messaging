<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxIngestor;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxWorker;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\InboundSecretProvider;
use Gajendrarahul\ReliableMessaging\Contracts\InboundSignatureVerifier;
use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxHttpTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/** A crash after the commit and before the answer: the sender never hears, and sends again. */
final class InboxFailpointTest extends InboxHttpTestCase
{
    /**
     * @return array<string, mixed>
     */
    protected function inboxSettings(): array
    {
        return ['processors' => ['stripe' => ['*' => ScriptedProcessor::class]]] + parent::inboxSettings();
    }

    protected function tearDown(): void
    {
        ScriptedProcessor::reset();

        parent::tearDown();
    }

    #[DataProvider('engines')]
    public function test_a_failure_between_the_commit_and_the_answer_loses_nothing_and_the_retry_is_a_duplicate(string $server): void
    {
        $db = $this->httpDatabase($server);
        $crash = new \ArrayObject(['now' => true]);
        $this->application()->bind(InboxIngestor::class, function ($app) use ($crash): InboxIngestor {
            $settings = $app->make(Settings::class);

            return new InboxIngestor(
                $settings->inboxSources,
                $settings->inboxMaxBodyBytes,
                $app->make(TenantContextResolver::class),
                $app->make(InboundSecretProvider::class),
                static fn (): InboundSignatureVerifier => $app->make(InboundSignatureVerifier::class),
                $app->make(TransactionRunner::class),
                $app->make(InboxRepository::class),
                $app->make(IdGenerator::class),
                $app->make(EventPublisher::class),
                $app->make(Clock::class),
                $app->make(LoggerInterface::class),
                static function () use ($crash): void {
                    if ($crash['now']) {
                        throw new \RuntimeException('the process died');
                    }
                },
            );
        });
        $request = $this->signer()->request('{"id":"e1"}', 'msg_1');

        $first = $this->send($request);
        $crash['now'] = false;
        $second = $this->send($request);

        self::assertSame(500, $first->getStatusCode(), 'the sender must not be told it worked');
        self::assertSame(1, $db->table('inbox_messages')->count(), 'the message was committed');
        $second->assertStatus(202)->assertJson(['status' => 'duplicate']);
        self::assertEquals(1, $db->table('inbox_messages')->value('duplicate_count'));
        self::assertSame($db->table('inbox_messages')->value('id'), $second->json('inbox_message_id'));

        // And it is processed once, however often the sender sent it.
        $this->application()->make(InboxWorker::class)->run(new WorkerOptions(memoryMb: 4096, stopWhenEmpty: true), new StopSignal);
        $this->send($request)->assertStatus(202);
        $this->application()->make(InboxWorker::class)->run(new WorkerOptions(memoryMb: 4096, stopWhenEmpty: true), new StopSignal);

        self::assertCount(1, ScriptedProcessor::$calls);
    }
}
