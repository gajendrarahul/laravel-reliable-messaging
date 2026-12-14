<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Testing\FakeTransport;
use Gajendrarahul\ReliableMessaging\Testing\FrozenClock;
use PHPUnit\Framework\TestCase;

/** The examples in docs/testing/test-utilities.md are code: they parse, and the ones that can run here do. */
final class PublicTestingExamplesTest extends TestCase
{
    public function test_every_code_block_of_the_page_is_valid_php(): void
    {
        $document = (string) file_get_contents(__DIR__.'/../../docs/testing/test-utilities.md');
        preg_match_all('/```php\n(.*?)```/s', $document, $blocks);

        self::assertGreaterThanOrEqual(4, count($blocks[1]));

        foreach ($blocks[1] as $block) {
            // A block holds a test method or plain statements. A method is put in a class so that it parses.
            $source = str_contains($block, 'public function')
                ? "<?php\nclass Example\n{\n".(string) preg_replace('/^use .*;\n/m', '', $block)."\n}\n"
                : "<?php\n".$block;

            try {
                self::assertNotSame([], token_get_all($source, TOKEN_PARSE));
            } catch (\ParseError $e) {
                self::fail("A code block of test-utilities.md does not parse: {$e->getMessage()}\n{$block}");
            }
        }
    }

    public function test_the_fake_transport_example_works_as_written(): void
    {
        $transport = new FakeTransport;
        $transport->willReturn(TransportResult::response(503), TransportResult::response(200));
        $transport->using(fn ($request) => null);

        $first = $transport->send($this->request());
        $second = $transport->send($this->request());
        $third = $transport->send($this->request());

        self::assertSame([503, 200, 200], [$first->httpStatus, $second->httpStatus, $third->httpStatus]);
        self::assertCount(3, $transport->requests());
    }

    public function test_the_frozen_clock_example_works_as_written(): void
    {
        $clock = new FrozenClock;
        $before = $clock->now();

        $clock->advance(120);

        self::assertSame(120, $clock->now()->getTimestamp() - $before->getTimestamp());
        self::assertSame(120_000_000_000, $clock->monotonicNanos());
    }

    private function request(): TransportRequest
    {
        return (new \ReflectionClass(TransportRequest::class))->newInstanceWithoutConstructor();
    }
}
