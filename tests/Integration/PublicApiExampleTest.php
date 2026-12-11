<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Runs the "Record a message" example from docs/api/public-api.md, so it cannot go stale. */
final class PublicApiExampleTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_the_documented_example_records_a_message(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $document = (string) file_get_contents(dirname(__DIR__, 2).'/docs/api/public-api.md');
        preg_match('/### Record a message\s+```php\n(.*?)\n```/s', $document, $match);
        $example = $match[1] ?? self::fail('The example is missing from the document.');

        // A namespace per run, because the example declares a class.
        $namespace = 'LrmDocExample'.bin2hex(random_bytes(6));
        $stubs = <<<'PHP'
            final class Order
            {
                public int $id = 42;
                public int $total_cents = 1999;

                public function save(): void
                {
                    \Illuminate\Support\Facades\DB::table('orders')->insert(['id' => $this->id]);
                }
            }
            $order = new Order;
            PHP;
        $file = (string) tempnam(sys_get_temp_dir(), 'lrm-example');
        file_put_contents($file, "<?php\nnamespace {$namespace};\n{$stubs}\n{$example}\n");

        try {
            require $file;
        } finally {
            unlink($file);
        }

        $row = $this->storedMessage($db);
        self::assertSame('order.placed', $row['event_type']);
        self::assertSame('order.placed:42', $row['idempotency_key']);
        self::assertSame('{"id":42,"total":1999}', $row['payload']);
        self::assertSame(1, $db->table('orders')->count());
    }
}
