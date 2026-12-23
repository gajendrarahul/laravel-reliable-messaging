<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Documentation;

use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordedMessage;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Laravel\ConfigValidator;
use Gajendrarahul\ReliableMessaging\Testing\FakeTransport;
use Gajendrarahul\ReliableMessaging\Tests\Support\DocExamples;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** docs/guides: getting-started, recording and endpoints. */
final class OutboxGuidesTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_the_getting_started_guide_ends_in_a_delivered_webhook(string $server): void
    {
        // Before anything starts the console, which only picks up commands defined before it does.
        $guide = new DocExamples('docs/guides/getting-started.md');
        $guide->run('event');
        $guide->run('commands');

        $db = $this->recordingDatabase($server);
        $transport = $this->fakeTransport();
        $kernel = $this->application()->make(Kernel::class);

        $exit = $kernel->call('demo:endpoint', ['url' => 'https://erp.example.com/hooks']);
        // Read once: reading empties the buffer.
        $output = $kernel->output();
        self::assertSame(0, $exit, $output);
        self::assertMatchesRegularExpression('/^SHOP_WEBHOOK_SECRET=whsec_\S+$/m', $output);
        self::assertSame(0, $kernel->call('demo:order', ['id' => '42']), $kernel->output());
        $this->work();

        self::assertCount(1, $transport->requests());
        self::assertSame(1, $db->table('outbox_deliveries')->where('status', 'delivered')->count());

        $guide->run('record');
        self::assertSame(2, $db->table('outbox_messages')->count());
        self::assertSame(1, $db->table('orders')->count());

        $guide->run('fake');
        self::assertSame(2, $db->table('outbox_messages')->count(), 'The fake stores nothing.');
    }

    #[DataProvider('engines')]
    public function test_the_readme_example(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $guide = new DocExamples('docs/guides/getting-started.md');
        $guide->run('event');
        // The README's block uses the class that the guide defines, so it runs beside it.
        $guide->run('overview', from: 'README.md');

        self::assertSame(1, $db->table('outbox_messages')->count());
        self::assertSame(1, $db->table('orders')->count());
    }

    #[DataProvider('engines')]
    public function test_the_recording_guide(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $guide = new DocExamples('docs/guides/recording.md');

        $variables = $guide->run('idempotent')['variables'];
        self::assertSame(1, $db->table('outbox_messages')->count());
        self::assertInstanceOf(RecordedMessage::class, $variables['first']);
        self::assertInstanceOf(RecordedMessage::class, $variables['again']);
        self::assertSame($variables['first']->messageId, $variables['again']->messageId);
        self::assertTrue($variables['again']->duplicate);

        $guide->run('context');
        self::assertSame(3, $db->table('outbox_messages')->count());
        self::assertSame(1, $db->table('outbox_messages')->where('correlation_id', 'request-123')->count());
        self::assertSame(1, $db->table('outbox_messages')->where('correlation_id', 'import-7')->count());
    }

    #[DataProvider('engines')]
    public function test_the_endpoints_guide(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $transport = $this->fakeTransport();
        $guide = new DocExamples('docs/guides/endpoints.md');

        $variables = $guide->run('manage')['variables'];
        $variables = $guide->run('rotate', $variables)['variables'];

        // Something for the dead-letter example to find: the receiver says "gone".
        $transport->willReturn(TransportResult::response(410));
        $this->recordOrder($db);
        $this->work();
        self::assertSame(1, $db->table('outbox_deliveries')->where('status', 'dead_lettered')->count());

        $guide->run('dead-letters', $variables);
        self::assertSame(1, $db->table('outbox_deliveries')->where('status', 'pending')->count());

        $guide->run('archive', $variables);
        self::assertSame(1, $db->table('webhook_endpoints')->whereNotNull('archived_at')->count());
    }

    public function test_the_internal_receiver_configuration_is_valid(): void
    {
        $config = (new DocExamples('docs/guides/endpoints.md'))->run('internal-config')['returned'];
        self::assertIsArray($config);
        $defaults = config('reliable-messaging');
        self::assertIsArray($defaults);
        self::assertIsArray($defaults['security']);
        self::assertIsArray($config['security']);

        self::assertSame(array_keys($defaults['security']), array_keys($config['security']), 'The example replaces the whole section.');

        $this->application()->make(ConfigValidator::class)->validate(array_replace($defaults, $config));
    }

    private function fakeTransport(): FakeTransport
    {
        $transport = new FakeTransport;
        $this->application()->instance(TransportDriver::class, $transport);

        return $transport;
    }

    private function recordOrder(Connection $db): void
    {
        $guide = new DocExamples('docs/guides/getting-started.md');
        $guide->run('event');
        $guide->run('record');
    }

    private function work(): void
    {
        $kernel = $this->application()->make(Kernel::class);
        $exit = $kernel->call('outbox:work', ['--stop-when-empty' => true, '--memory' => '4096']);

        self::assertSame(0, $exit, $kernel->output());
    }
}
