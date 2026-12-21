<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Infrastructure\Observability\StructuredLogger;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class LogContextTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function directions(): array
    {
        return [
            'delivery' => ['messaging.delivery.failed', 'outbound'],
            'circuit' => ['messaging.circuit.opened', 'outbound'],
            'lease recovery' => ['messaging.lease.recovered', 'outbound'],
            'inbox' => ['messaging.inbox.rejected', 'inbound'],
            'inbox worker' => ['messaging.inbox_worker.started', 'inbound'],
            'worker' => ['messaging.worker.started', 'system'],
            'internal error' => ['messaging.internal_error', 'system'],
        ];
    }

    #[DataProvider('directions')]
    public function test_every_line_says_which_direction_it_belongs_to(string $message, string $direction): void
    {
        $inner = new RecordingLogger;

        (new StructuredLogger($inner))->warning($message, ['tenant_id' => 'acme']);

        self::assertStringContainsString("[messaging.direction] => {$direction}", $inner->everything[0]);
        self::assertStringContainsString('[tenant_id] => acme', $inner->everything[0]);
    }

    public function test_a_direction_the_caller_chose_is_kept(): void
    {
        $inner = new RecordingLogger;

        (new StructuredLogger($inner))->info('messaging.worker.started', ['messaging.direction' => 'outbound']);

        self::assertStringContainsString('[messaging.direction] => outbound', $inner->everything[0]);
    }

    public function test_nothing_that_could_carry_a_secret_or_a_payload_is_written(): void
    {
        $inner = new RecordingLogger;

        (new StructuredLogger($inner))->error('messaging.delivery.failed', [
            'secret_encrypted' => 'SECRET-VALUE',
            'Signature' => 'SIG-VALUE',
            'authorization' => 'Bearer AUTH-VALUE',
            'payload' => 'PAYLOAD-VALUE',
            'response_body' => 'BODY-VALUE',
            'headers' => ['x' => 'HEADER-VALUE'],
            'api_token' => 'TOKEN-VALUE',
            'delivery_id' => 'd-1',
        ]);

        foreach (['SECRET-VALUE', 'SIG-VALUE', 'AUTH-VALUE', 'PAYLOAD-VALUE', 'BODY-VALUE', 'HEADER-VALUE', 'TOKEN-VALUE'] as $value) {
            self::assertStringNotContainsString($value, $inner->everything[0]);
        }

        self::assertStringContainsString('[delivery_id] => d-1', $inner->everything[0]);
    }

    public function test_a_size_or_a_count_under_a_sensitive_name_is_kept_but_a_value_of_that_name_is_not(): void
    {
        $inner = new RecordingLogger;

        (new StructuredLogger($inner))->warning('messaging.inbox.rejected', [
            'payload_bytes' => 1200000,
            'max_payload_bytes' => 1048576,
            'headers_count' => 12,
            'payload_bytes_text' => 'TEXT-VALUE',
            'password' => 123456789,
            'token_bytes' => 'TOKEN-AS-TEXT',
            'token' => 987654321,
        ]);

        $logged = $inner->everything[0];
        self::assertStringContainsString('[payload_bytes] => 1200000', $logged);
        self::assertStringContainsString('[max_payload_bytes] => 1048576', $logged);
        self::assertStringContainsString('[headers_count] => 12', $logged);

        foreach (['TEXT-VALUE', '123456789', 'TOKEN-AS-TEXT', '987654321'] as $value) {
            self::assertStringNotContainsString($value, $logged);
        }
    }

    public function test_a_lease_token_is_cut_to_eight_characters(): void
    {
        $inner = new RecordingLogger;

        (new StructuredLogger($inner))->debug('messaging.delivery.succeeded', ['lease' => '0123456789abcdef-rest']);

        self::assertStringContainsString('[lease] => 01234567'."\n", $inner->everything[0]);
        self::assertStringNotContainsString('89abcdef', $inner->everything[0]);
    }

    public function test_a_successful_delivery_is_debug_unless_the_configuration_says_info(): void
    {
        $quiet = new RecordingLogger;
        $loud = new RecordingLogger;

        (new StructuredLogger($quiet))->debug('messaging.delivery.succeeded');
        (new StructuredLogger($loud, true))->debug('messaging.delivery.succeeded');
        (new StructuredLogger($loud, true))->debug('messaging.delivery.deferred');

        self::assertSame(['debug messaging.delivery.succeeded'], $quiet->lines);
        self::assertSame(['info messaging.delivery.succeeded', 'debug messaging.delivery.deferred'], $loud->lines);
    }

    public function test_a_log_channel_that_throws_does_not_reach_the_caller(): void
    {
        $inner = new class extends AbstractLogger
        {
            /**
             * @param  array<string, mixed>  $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('disk full');
            }
        };

        (new StructuredLogger($inner))->critical('messaging.transaction_leak');

        $this->addToAssertionCount(1);
    }

    public function test_the_catalog_messages_are_the_ones_the_code_writes(): void
    {
        $catalog = (string) file_get_contents(__DIR__.'/../../docs/observability/logging.md');
        $known = [];

        foreach ($this->sourceFiles() as $file) {
            preg_match_all("/logger->(?:debug|info|notice|warning|error|critical)\\('(messaging\\.[a-z_.]+)'/", (string) file_get_contents($file), $found);
            array_push($known, ...$found[1]);
        }

        self::assertNotSame([], $known);

        $missing = array_values(array_filter(
            array_unique($known),
            static fn (string $message): bool => ! str_contains($catalog, "`{$message}`"),
        ));

        self::assertSame([], $missing, 'a log message that is not in docs/observability/logging.md');
    }

    /**
     * @return list<string>
     */
    private function sourceFiles(): array
    {
        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../src')) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
