<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Retry\BoundedRetryPolicy;
use Gajendrarahul\ReliableMessaging\Application\Retry\ExponentialJitterRetryPolicy;
use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Testing\SeededRandomSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExponentialJitterRetryPolicyTest extends TestCase
{
    /**
     * The table in docs/reliability/retry-policy.md.
     *
     * @return array<string, array{int, int}> failed attempt, longest wait
     */
    public static function ceilings(): array
    {
        $ceilings = [1 => 5, 2 => 10, 3 => 20, 4 => 40, 5 => 80, 6 => 160, 7 => 320, 8 => 640, 9 => 1280, 10 => 2560, 11 => 3600, 49 => 3600];
        $cases = [];

        foreach ($ceilings as $attempt => $ceiling) {
            $cases["attempt {$attempt}"] = [$attempt, $ceiling];
        }

        return $cases;
    }

    #[DataProvider('ceilings')]
    public function test_the_wait_is_between_one_second_and_the_ceiling(int $attempt, int $ceiling): void
    {
        self::assertSame($ceiling, $this->policy()->ceiling($attempt));

        $policy = $this->policy();

        for ($i = 0; $i < 200; $i++) {
            $delay = $policy->decide(new RetryContext($attempt, 50, FailureClass::Transient))->delaySeconds;

            self::assertGreaterThanOrEqual(1, $delay);
            self::assertLessThanOrEqual($ceiling, $delay);
        }
    }

    public function test_the_extremes_of_the_range_are_used(): void
    {
        self::assertSame(80, $this->policy($this->always(max: true))->decide($this->failed(5))->delaySeconds);
        // A draw of zero still waits a second.
        self::assertSame(1, $this->policy($this->always(max: false))->decide($this->failed(5))->delaySeconds);
    }

    public function test_a_huge_multiplier_does_not_overflow(): void
    {
        $policy = new ExponentialJitterRetryPolicy(new SeededRandomSource, 3600, 1000.0, 86400, true, 3600);

        self::assertSame(86400, $policy->ceiling(50));
    }

    /**
     * @return array<string, array{?int, bool, int}> Retry-After, honoured, expected wait when the draw is zero
     */
    public static function retryAfter(): array
    {
        return [
            'raises the wait' => [120, true, 120],
            'is capped' => [86400, true, 3600],
            'of zero changes nothing' => [0, true, 1],
            'absent' => [null, true, 1],
            'switched off' => [120, false, 1],
        ];
    }

    #[DataProvider('retryAfter')]
    public function test_retry_after(?int $header, bool $honour, int $expected): void
    {
        $policy = new ExponentialJitterRetryPolicy($this->always(max: false), 5, 2.0, 3600, $honour, 3600);

        self::assertSame($expected, $policy->decide(new RetryContext(1, 12, FailureClass::Transient, $header))->delaySeconds);
    }

    public function test_retry_after_never_shortens_the_wait(): void
    {
        $policy = $this->policy($this->always(max: true));

        self::assertSame(80, $policy->decide(new RetryContext(5, 12, FailureClass::Transient, 2))->delaySeconds);
    }

    public function test_the_last_attempt_is_not_retried(): void
    {
        self::assertSame(BoundedRetryPolicy::ATTEMPTS_EXHAUSTED, $this->policy()->decide($this->failed(12))->deadLetterReason);
    }

    #[DataProvider('finalClasses')]
    public function test_only_transient_failures_are_retried(FailureClass $class): void
    {
        $decision = $this->policy()->decide(new RetryContext(1, 12, $class));

        self::assertSame(BoundedRetryPolicy::NOT_RETRYABLE, $decision->deadLetterReason);
    }

    /**
     * @return array<string, array{FailureClass}>
     */
    public static function finalClasses(): array
    {
        return [
            'permanent' => [FailureClass::Permanent],
            'security' => [FailureClass::Security],
            'configuration' => [FailureClass::Configuration],
        ];
    }

    /**
     * Full jitter after attempt 5 is uniform over 0 to 80 seconds. The seed is
     * fixed, so this cannot fail by chance.
     */
    public function test_the_waits_are_spread_evenly(): void
    {
        $policy = $this->policy();
        $samples = 100_000;
        $sum = 0;
        // Sixteen groups of five seconds; a draw of 0 and of 1 both wait 1 s, which stays in the first.
        $groups = array_fill(0, 16, 0);

        for ($i = 0; $i < $samples; $i++) {
            $delay = (int) $policy->decide($this->failed(5))->delaySeconds;
            $sum += $delay;
            $groups[min(15, intdiv($delay - 1, 5))]++;
        }

        self::assertEqualsWithDelta(40.0, $sum / $samples, 1.0);

        // The draws are 0..80 (81 values). The first group holds 0..5, which is
        // six of them; the others hold five each.
        $chiSquare = 0.0;

        foreach ($groups as $group => $count) {
            $expected = $samples * ($group === 0 ? 6 : 5) / 81;
            $chiSquare += ($count - $expected) ** 2 / $expected;
        }

        // The 1% point of chi-square with 15 degrees of freedom.
        self::assertLessThan(30.58, $chiSquare);
    }

    private function policy(?RandomSource $random = null): ExponentialJitterRetryPolicy
    {
        return new ExponentialJitterRetryPolicy($random ?? new SeededRandomSource(42), 5, 2.0, 3600, true, 3600);
    }

    private function failed(int $attempt): RetryContext
    {
        return new RetryContext($attempt, 12, FailureClass::Transient);
    }

    private function always(bool $max): RandomSource
    {
        return new class($max) implements RandomSource
        {
            public function __construct(private readonly bool $max) {}

            public function integer(int $min, int $max): int
            {
                return $this->max ? $max : $min;
            }
        };
    }
}
