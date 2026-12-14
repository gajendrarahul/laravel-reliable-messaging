<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContextStack;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

final class CorrelationMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('messaging.correlation')->get('/probe', static fn (): array => ['correlation' => Messaging::context()->correlationId]);
    }

    public function test_a_request_gets_a_new_uuid_v7_and_the_answer_carries_it(): void
    {
        $response = $this->getJson('/probe');

        $id = $response->json('correlation');
        self::assertIsString($id);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $id);
        self::assertSame($id, $response->headers->get('X-Correlation-Id'));
    }

    public function test_every_request_gets_its_own_id(): void
    {
        self::assertNotSame($this->getJson('/probe')->json('correlation'), $this->getJson('/probe')->json('correlation'));
    }

    public function test_an_incoming_id_is_ignored_by_default(): void
    {
        $response = $this->getJson('/probe', ['X-Correlation-Id' => 'from-the-outside']);

        self::assertNotSame('from-the-outside', $response->json('correlation'));
    }

    public function test_an_incoming_id_is_used_when_the_configuration_trusts_it(): void
    {
        config()->set('reliable-messaging.observability.trust_incoming_correlation', true);

        $response = $this->getJson('/probe', ['X-Correlation-Id' => 'req-123.abc:7']);

        self::assertSame('req-123.abc:7', $response->json('correlation'));
        self::assertSame('req-123.abc:7', $response->headers->get('X-Correlation-Id'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusable(): array
    {
        return [
            'empty' => [''],
            'too long' => [str_repeat('a', 101)],
            'a space' => ['two words'],
            'a newline' => ["id\nX-Injected: yes"],
            'markup' => ['<script>'],
            'a quote' => ['a"b'],
        ];
    }

    #[DataProvider('unusable')]
    public function test_an_incoming_id_that_is_not_plain_text_of_a_sensible_length_is_replaced(string $value): void
    {
        config()->set('reliable-messaging.observability.trust_incoming_correlation', true);

        $response = $this->getJson('/probe', ['X-Correlation-Id' => $value]);

        $id = $response->json('correlation');
        self::assertIsString($id);
        self::assertNotSame($value, $id);
        self::assertMatchesRegularExpression('/\A[0-9a-f-]{36}\z/', $id);
    }

    public function test_the_context_is_gone_when_the_request_is_over(): void
    {
        $this->getJson('/probe');

        self::assertNull($this->application()->make(MessageContextStack::class)->current());
    }
}
