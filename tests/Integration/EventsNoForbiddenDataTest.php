<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Observability\EventMetrics;
use Gajendrarahul\ReliableMessaging\Application\Observability\MeteredEventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingMetrics;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The canary test: a payload, a signing secret, a response body and a URL
 * userinfo that must never appear in an event, a log line or a metric.
 */
final class EventsNoForbiddenDataTest extends CircuitTestCase
{
    private const PAYLOAD_CANARY = 'PAYLOAD-CANARY-5d1e9c';

    private const BODY_CANARY = 'RESPONSE-BODY-CANARY-77aa';

    /** Words that name data an event must not carry. `payloadMatches` is a boolean about a payload, not the payload. */
    private const FORBIDDEN_PROPERTY_PARTS = ['secret', 'signature', 'body', 'header', 'url', 'token', 'authorization', 'password', 'excerpt'];

    public function test_no_event_has_a_property_that_could_carry_a_secret_a_payload_or_a_response(): void
    {
        $checked = 0;

        foreach (glob(__DIR__.'/../../src/Events/*/*.php') ?: [] as $file) {
            $class = 'Gajendrarahul\\ReliableMessaging\\Events\\'.basename(dirname($file)).'\\'.basename($file, '.php');
            self::assertTrue(class_exists($class), $class);

            foreach ((new \ReflectionClass($class))->getProperties() as $property) {
                $name = strtolower($property->getName());

                foreach (self::FORBIDDEN_PROPERTY_PARTS as $part) {
                    self::assertStringNotContainsString($part, $name, "{$class}::\${$property->getName()}");
                }

                if (str_contains($name, 'payload')) {
                    self::assertSame('payloadMatches', $property->getName(), "{$class} carries a payload");
                }
            }

            $checked++;
        }

        self::assertGreaterThan(25, $checked);
    }

    #[DataProvider('engines')]
    public function test_the_canaries_reach_no_event_log_line_or_metric(string $server): void
    {
        config()->set('reliable-messaging.observability.metrics_recorder', RecordingMetrics::class);
        config()->set('reliable-messaging.observability.log_level', 'info');
        $this->application()->singleton(RecordingMetrics::class);
        $db = $this->circuitDatabase($server);
        $metrics = $this->application()->make(RecordingMetrics::class);
        // Real metrics wiring in front of the harness's event recorder.
        $this->application()->instance(EventPublisher::class, new MeteredEventPublisher(
            $this->events,
            new EventMetrics($metrics),
            true,
        ));

        $endpoint = $this->insertEndpoint($db, ['url' => 'https://hooks.example.test/in']);
        $messages = [];

        foreach (range(1, 8) as $i) {
            $message = $this->insertMessage($db, ['payload' => json_encode(['canary' => self::PAYLOAD_CANARY, 'n' => $i], JSON_THROW_ON_ERROR)]);
            $messages[] = $this->insertDelivery($db, $message, $endpoint, ['available_at' => sprintf('2026-01-01 00:00:%02d', $i), 'max_attempts' => 2]);
        }

        // The first delivery succeeds, the rest fail with a body that quotes the secret and the payload.
        $this->transport->using(fn (): TransportResult => TransportResult::response(
            count($this->transport->requests()) === 1 ? 200 : 503,
            12,
            null,
            self::BODY_CANARY.' '.self::PAYLOAD_CANARY.' '.self::SECRET,
        ));

        $this->work();
        $this->recover();

        self::assertNotSame([], $this->events->published);
        self::assertNotSame([], $this->logger->everything);
        self::assertNotSame([], $metrics->calls);

        $everything = print_r($this->events->published, true).implode("\n", $this->logger->everything).print_r($metrics->calls, true);

        foreach ([self::PAYLOAD_CANARY, self::BODY_CANARY, self::SECRET, 'whsec_', 'v1,'] as $canary) {
            self::assertStringNotContainsString($canary, $everything, "{$canary} leaked");
        }
    }
}
