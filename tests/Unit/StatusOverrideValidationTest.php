<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;
use Gajendrarahul\ReliableMessaging\Domain\Transport\ResponseClassifier;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Laravel\ConfigValidator;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** retry.status_overrides, and the other retry settings. */
final class StatusOverrideValidationTest extends TestCase
{
    public function test_the_default_retry_settings_are_valid(): void
    {
        $settings = $this->settings([]);

        self::assertSame(
            [5, 2.0, 3600, true, 3600, []],
            [
                $settings->retryInitialDelaySeconds, $settings->retryMultiplier, $settings->retryMaxDelaySeconds,
                $settings->retryHonorRetryAfter, $settings->retryAfterMaxSeconds, $settings->retryStatusOverrides,
            ],
        );
    }

    public function test_a_status_can_be_reclassified(): void
    {
        $settings = $this->settings(['status_overrides' => ['409' => 'transient', 503 => 'permanent', '401' => 'permanent']]);

        self::assertSame(
            [409 => FailureClass::Transient, 503 => FailureClass::Permanent, 401 => FailureClass::Permanent],
            $settings->retryStatusOverrides,
        );

        $classifier = new ResponseClassifier($settings->retryStatusOverrides);
        $conflict = $classifier->classify(TransportResult::response(409));
        self::assertNotNull($conflict);
        // The code still says what the receiver answered.
        self::assertSame([FailureClass::Transient, FailureCode::Http409], [$conflict->class, $conflict->code]);
        self::assertSame(FailureClass::Permanent, $classifier->classify(TransportResult::response(503))?->class);
        self::assertSame(FailureClass::Transient, $classifier->classify(TransportResult::response(502))?->class);
        self::assertNull($classifier->classify(TransportResult::response(200)));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function refused(): array
    {
        return [
            'not an array' => ['409'],
            'a success' => [[204 => 'transient']],
            'not a status' => [[99 => 'transient']],
            'a status that does not exist' => [[600 => 'transient']],
            'a name instead of a status' => [['conflict' => 'transient']],
            'an unknown class' => [[409 => 'retry']],
            'a class that is not text' => [[409 => true]],
            'a refused credential made retryable' => [[401 => 'transient']],
            'a forbidden request made retryable' => [[403 => 'transient']],
            'a redirect made retryable' => [[302 => 'transient']],
        ];
    }

    #[DataProvider('refused')]
    public function test_an_override_that_is_not_allowed_is_refused(mixed $overrides): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('retry.status_overrides');

        $this->settings(['status_overrides' => $overrides]);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function badSettings(): array
    {
        return [
            'no first delay' => ['initial_delay_seconds', 0],
            'delays that shrink' => ['multiplier', 0.5],
            'a multiplier that is text' => ['multiplier', '2'],
            'a cap below the first delay' => ['max_delay_seconds', 4],
            'a cap of more than a year' => ['max_delay_seconds', 31_536_001],
            'a negative Retry-After cap' => ['retry_after_max_seconds', -1],
            'a switch that is not a boolean' => ['honor_retry_after', 1],
        ];
    }

    #[DataProvider('badSettings')]
    public function test_a_bad_retry_setting_names_its_key(string $key, mixed $value): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage("retry.{$key}");

        $this->settings([$key => $value]);
    }

    /**
     * @param  array<string, mixed>  $retry
     */
    private function settings(array $retry): Settings
    {
        $config = require dirname(__DIR__, 2).'/config/reliable-messaging.php';
        self::assertIsArray($config);
        self::assertIsArray($config['retry']);
        $config['retry'] = array_replace($config['retry'], $retry);

        return (new ConfigValidator)->validate($config);
    }
}
