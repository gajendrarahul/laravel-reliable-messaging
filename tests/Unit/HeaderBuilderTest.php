<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\BuildRequest;
use Gajendrarahul\ReliableMessaging\Infrastructure\Serialization\JsonMessageSerializer;
use Gajendrarahul\ReliableMessaging\Tests\Support\FrozenClock;
use Gajendrarahul\ReliableMessaging\Tests\Support\PipelineFixtures;
use PHPUnit\Framework\TestCase;

final class HeaderBuilderTest extends TestCase
{
    public function test_it_builds_the_headers_and_body_of_the_request(): void
    {
        $state = PipelineFixtures::state();
        $state->message = PipelineFixtures::message();
        $state->attempt = 3;
        $serializer = new JsonMessageSerializer;

        $report = (new BuildRequest($serializer, new FrozenClock, 'Agent/1.0'))->handle($state);

        self::assertNull($report);
        self::assertSame([
            'Content-Type' => 'application/json',
            'User-Agent' => 'Agent/1.0',
            'webhook-id' => PipelineFixtures::MESSAGE,
            'webhook-timestamp' => '1767225600',
            'webhook-delivery-id' => PipelineFixtures::DELIVERY,
            'webhook-attempt' => '3',
            'webhook-event-type' => 'order.placed',
        ], $state->headers);
        self::assertSame($serializer->envelope(PipelineFixtures::message()), $state->body);
        self::assertSame(1_767_225_600, $state->timestamp);
    }
}
