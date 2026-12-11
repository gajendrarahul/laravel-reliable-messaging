<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;

final class OutboxWorkCommandTest extends DispatchTestCase
{
    /** The test runner uses more memory than the default limit allows. */
    private const OPTIONS = ['--stop-when-empty' => true, '--memory' => '4096'];

    #[DataProvider('engines')]
    public function test_it_delivers_and_reports_what_it_did(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);

        [$exit, $output] = $this->command(self::OPTIONS + ['-v' => true]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('single tenancy, batch 10', $output);
        self::assertStringContainsString('delivered d='.substr($id, -8), $output);
        self::assertStringContainsString('after 1 deliveries: 1 delivered', $output);
    }

    #[DataProvider('engines')]
    public function test_a_broken_http_setting_stops_it_before_anything_is_claimed(string $server): void
    {
        config()->set('reliable-messaging.http.ca_bundle', '/does/not/exist.pem');
        $db = $this->recordingDatabase($server);
        [$id] = $this->pending($db);

        [$exit, $output] = $this->command(self::OPTIONS);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('http.ca_bundle', $output);
        self::assertSame('pending', $this->delivery($db, $id)['status']);
    }

    public function test_deliveries_go_over_http_unless_another_transport_is_bound(): void
    {
        self::assertSame('http', $this->application()->make(TransportDriver::class)->name());
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function badOptions(): array
    {
        return [
            'batch of zero' => [['--batch' => '0']],
            'batch that is not a number' => [['--batch' => 'ten']],
            'sleep range backwards' => [['--sleep-min' => '500', '--sleep-max' => '100']],
            'shard without separate tenancy' => [['--tenant-shard' => '0/2']],
        ];
    }

    /**
     * @param  array<string, string>  $options
     */
    #[DataProvider('badOptions')]
    public function test_bad_options_exit_with_2(array $options): void
    {
        $this->useFakes();

        [$exit, $output] = $this->command($options);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('Invalid option', $output);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    private function command(array $options): array
    {
        $kernel = $this->application()->make(Kernel::class);

        return [$kernel->call('outbox:work', $options), $kernel->output()];
    }
}
