<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Runs the examples from docs/api/public-api.md, so they cannot go stale. */
final class PublicApiExampleTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_the_documented_endpoint_example_runs(string $server): void
    {
        $db = $this->recordingDatabase($server);

        $this->runExample('Manage endpoints', <<<'PHP'
            use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
            use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
            use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;
            $tenant = new TenantContext('default', 'lrm');
            PHP);

        self::assertSame(1, $db->table('webhook_endpoints')->whereNotNull('archived_at')->count());
        self::assertSame(4, $db->table('messaging_audit_log')->count());
    }

    #[DataProvider('engines')]
    public function test_the_documented_example_records_a_message(string $server): void
    {
        $db = $this->recordingDatabase($server);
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
        $this->runExample('Record a message', $stubs);

        $row = $this->storedMessage($db);
        self::assertSame('order.placed', $row['event_type']);
        self::assertSame('order.placed:42', $row['idempotency_key']);
        self::assertSame('{"id":42,"total":1999}', $row['payload']);
        self::assertSame(1, $db->table('orders')->count());
    }

    /** Runs the first PHP block under a heading, after $setup. */
    private function runExample(string $heading, string $setup): void
    {
        $document = (string) file_get_contents(dirname(__DIR__, 2).'/docs/api/public-api.md');
        preg_match('/### '.preg_quote($heading, '/').'\s+```php\n(.*?)\n```/s', $document, $match);
        $example = $match[1] ?? self::fail("The \"{$heading}\" example is missing from the document.");

        // A namespace per run, because an example may declare a class.
        $namespace = 'LrmDocExample'.bin2hex(random_bytes(6));
        $file = (string) tempnam(sys_get_temp_dir(), 'lrm-example');
        file_put_contents($file, "<?php\nnamespace {$namespace};\n{$setup}\n{$example}\n");

        try {
            require $file;
        } finally {
            unlink($file);
        }
    }
}
