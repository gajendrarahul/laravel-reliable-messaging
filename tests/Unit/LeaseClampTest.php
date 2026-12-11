<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\EffectiveTimeouts;
use Gajendrarahul\ReliableMessaging\Tests\Support\PipelineFixtures;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A request must finish before its lease runs out. */
final class LeaseClampTest extends TestCase
{
    /**
     * With a 60 second lease and a 30 second margin.
     *
     * @return array<string, array{?int, ?int, array{int, int}, bool}> timeout, connect timeout, used, warned
     */
    public static function endpoints(): array
    {
        return [
            'the defaults' => [null, null, [5, 15], false],
            'its own values that fit' => [20, 8, [8, 20], false],
            'exactly what is left' => [25, null, [5, 25], false],
            'one second too long' => [26, null, [5, 25], true],
            'far too long' => [60, null, [5, 25], true],
            'a connect timeout that leaves nothing' => [10, 30, [30, 1], true],
        ];
    }

    /**
     * @param  array{int, int}  $expected
     */
    #[DataProvider('endpoints')]
    public function test_the_total_timeout_is_cut_to_fit_the_lease(?int $timeout, ?int $connect, array $expected, bool $warned): void
    {
        $logger = new RecordingLogger;
        $timeouts = new EffectiveTimeouts(5, 15, 60, 30, $logger);
        $endpoint = PipelineFixtures::endpoint(timeout: $timeout, connectTimeout: $connect);

        self::assertSame($expected, $timeouts->for($endpoint));
        self::assertSame($expected, $timeouts->for($endpoint));
        // Once per endpoint, not once per delivery.
        self::assertSame($warned ? ['warning messaging.endpoint.timeout_clamped'] : [], $logger->lines);
    }
}
