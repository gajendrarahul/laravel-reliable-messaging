<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitDecision;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitSettings;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitSignal;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitSnapshot;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitState;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitTransition;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitTransitions;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use PHPUnit\Framework\TestCase;

/** Every row of the tables in docs/reliability/circuit-breaker.md. */
final class CircuitTransitionsTest extends TestCase
{
    private CircuitSettings $settings;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->settings = new CircuitSettings(true, 5, 60, 900, 120);
        $this->now = new \DateTimeImmutable('2026-01-01 12:00:00.000000', new \DateTimeZone('UTC'));
    }

    private function at(int $seconds): \DateTimeImmutable
    {
        return $this->now->modify(($seconds >= 0 ? '+' : '').$seconds.' seconds');
    }

    private function open(int $nextProbeIn = 30, int $trips = 1): CircuitSnapshot
    {
        return new CircuitSnapshot(CircuitState::Open, 5, $trips, $this->at(-30), $this->at($nextProbeIn));
    }

    private function halfOpen(int $expiresIn = 100, string $token = 'probe-1', int $trips = 1): CircuitSnapshot
    {
        return new CircuitSnapshot(CircuitState::HalfOpen, 5, $trips, $this->at(-300), $this->at(-10), $token, $this->at($expiresIn));
    }

    // Acquire

    public function test_a_closed_circuit_allows_and_writes_nothing(): void
    {
        $result = CircuitTransitions::acquire(new CircuitSnapshot(consecutiveFailures: 2), $this->now, $this->settings, 'new');

        self::assertNull($result->decision->deferSeconds);
        self::assertNull($result->decision->probeToken);
        self::assertSame(2, $result->decision->consecutiveFailures);
        self::assertFalse($result->wonProbe());
    }

    public function test_an_open_circuit_before_its_probe_time_defers_until_then(): void
    {
        $result = CircuitTransitions::acquire($this->open(30), $this->now, $this->settings, 'new');

        self::assertSame(30, $result->decision->deferSeconds);
        self::assertSame(DeferReason::CircuitOpen, $result->decision->reason);
        self::assertSame(CircuitState::Open, $result->after->state);
    }

    public function test_an_open_circuit_defers_for_at_least_one_second(): void
    {
        $result = CircuitTransitions::acquire(new CircuitSnapshot(CircuitState::Open, 5, 1, null, $this->at(0)->modify('+200 milliseconds')), $this->now, $this->settings, 'new');

        self::assertSame(1, $result->decision->deferSeconds);
    }

    public function test_an_open_circuit_at_its_probe_time_gives_one_caller_the_probe(): void
    {
        $result = CircuitTransitions::acquire($this->open(0), $this->now, $this->settings, 'new');

        self::assertSame('new', $result->decision->probeToken);
        self::assertNull($result->decision->deferSeconds);
        self::assertSame(CircuitState::HalfOpen, $result->after->state);
        self::assertSame('new', $result->after->probeToken);
        self::assertEquals($this->at(120), $result->after->probeExpiresAt);
    }

    public function test_a_half_open_circuit_with_a_live_probe_defers_the_others(): void
    {
        $result = CircuitTransitions::acquire($this->halfOpen(100), $this->now, $this->settings, 'new');

        self::assertSame(100, $result->decision->deferSeconds);
        self::assertSame(DeferReason::ProbeInProgress, $result->decision->reason);
        self::assertSame('probe-1', $result->after->probeToken);
    }

    public function test_a_probe_about_to_expire_still_defers_the_others_for_five_seconds(): void
    {
        $result = CircuitTransitions::acquire($this->halfOpen(2), $this->now, $this->settings, 'new');

        self::assertSame(5, $result->decision->deferSeconds);
    }

    public function test_an_expired_probe_can_be_taken_over(): void
    {
        $result = CircuitTransitions::acquire($this->halfOpen(-1), $this->now, $this->settings, 'new');

        self::assertSame('new', $result->decision->probeToken);
        self::assertSame('new', $result->after->probeToken);
        self::assertSame(CircuitState::HalfOpen, $result->after->state);
    }

    // Record, closed

    public function test_a_success_on_a_healthy_closed_circuit_writes_nothing(): void
    {
        $step = CircuitTransitions::record(new CircuitSnapshot, CircuitDecision::allow(), CircuitSignal::Success, $this->now, $this->settings);

        self::assertFalse($step->write);
        self::assertNull($step->change);
    }

    public function test_a_success_after_failures_resets_the_count(): void
    {
        $step = CircuitTransitions::record(new CircuitSnapshot(consecutiveFailures: 3), CircuitDecision::allow(3), CircuitSignal::Success, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertSame(0, $step->after->consecutiveFailures);
        self::assertEquals($this->now, $step->after->lastSuccessAt);
        self::assertNull($step->change);
    }

    public function test_a_failure_below_the_threshold_counts(): void
    {
        $step = CircuitTransitions::record(new CircuitSnapshot(consecutiveFailures: 3), CircuitDecision::allow(3), CircuitSignal::Failure, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertSame(4, $step->after->consecutiveFailures);
        self::assertSame(CircuitState::Closed, $step->after->state);
        self::assertNull($step->change);
    }

    public function test_the_failure_that_reaches_the_threshold_opens_the_circuit(): void
    {
        $step = CircuitTransitions::record(new CircuitSnapshot(consecutiveFailures: 4), CircuitDecision::allow(4), CircuitSignal::Failure, $this->now, $this->settings);

        self::assertSame(CircuitState::Open, $step->after->state);
        self::assertSame(5, $step->after->consecutiveFailures);
        self::assertSame(1, $step->after->consecutiveTrips);
        self::assertEquals($this->now, $step->after->openedAt);
        self::assertEquals($this->at(60), $step->after->nextProbeAt);
        self::assertNotNull($step->change);
        self::assertSame(CircuitTransition::Opened, $step->change->transition);
        self::assertSame(5, $step->change->consecutiveFailures);
        self::assertEquals($this->at(60), $step->change->nextProbeAt);
    }

    public function test_a_failure_after_another_worker_opened_the_circuit_only_notes_the_time(): void
    {
        $step = CircuitTransitions::record($this->open(30), CircuitDecision::allow(), CircuitSignal::Failure, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertSame(5, $step->after->consecutiveFailures);
        self::assertSame(1, $step->after->consecutiveTrips);
        self::assertEquals($this->at(30), $step->after->nextProbeAt);
        self::assertEquals($this->now, $step->after->lastFailureAt);
        self::assertNull($step->change);
    }

    public function test_a_success_after_another_worker_opened_the_circuit_changes_nothing(): void
    {
        $step = CircuitTransitions::record($this->open(30), CircuitDecision::allow(), CircuitSignal::Success, $this->now, $this->settings);

        self::assertFalse($step->write);
    }

    public function test_ignored_and_reachable_outcomes_never_touch_a_closed_circuit(): void
    {
        foreach ([CircuitSignal::Ignored, CircuitSignal::Reachable] as $signal) {
            $step = CircuitTransitions::record(new CircuitSnapshot(consecutiveFailures: 3), CircuitDecision::allow(3), $signal, $this->now, $this->settings);

            self::assertFalse($step->write, $signal->value);
        }
    }

    // Record, probe

    public function test_a_successful_probe_closes_the_circuit(): void
    {
        $step = CircuitTransitions::record($this->halfOpen(), CircuitDecision::probe('probe-1'), CircuitSignal::Success, $this->now, $this->settings);

        self::assertSame(CircuitState::Closed, $step->after->state);
        self::assertSame(0, $step->after->consecutiveFailures);
        self::assertSame(0, $step->after->consecutiveTrips);
        self::assertNull($step->after->probeToken);
        self::assertNull($step->after->probeExpiresAt);
        self::assertNull($step->after->nextProbeAt);
        self::assertEquals($this->now, $step->after->lastSuccessAt);
        self::assertNotNull($step->change);
        self::assertSame(CircuitTransition::Closed, $step->change->transition);
        self::assertSame(300, $step->change->openSeconds);
    }

    public function test_a_permanent_4xx_probe_also_closes_the_circuit(): void
    {
        $step = CircuitTransitions::record($this->halfOpen(), CircuitDecision::probe('probe-1'), CircuitSignal::Reachable, $this->now, $this->settings);

        self::assertSame(CircuitState::Closed, $step->after->state);
    }

    public function test_a_failed_probe_reopens_with_a_longer_cooldown(): void
    {
        $step = CircuitTransitions::record($this->halfOpen(trips: 1), CircuitDecision::probe('probe-1'), CircuitSignal::Failure, $this->now, $this->settings);

        self::assertSame(CircuitState::Open, $step->after->state);
        self::assertSame(2, $step->after->consecutiveTrips);
        self::assertEquals($this->at(120), $step->after->nextProbeAt);
        self::assertNull($step->after->probeToken);
        self::assertNull($step->after->probeExpiresAt);
        self::assertEquals($this->at(-300), $step->after->openedAt, 'the circuit has been open since the first trip');
        self::assertSame(CircuitTransition::Opened, $step->change?->transition);
    }

    public function test_a_probe_with_an_ignored_outcome_is_given_back_and_can_be_taken_at_once(): void
    {
        $half = $this->halfOpen(trips: 2);
        $step = CircuitTransitions::record($half, CircuitDecision::probe('probe-1'), CircuitSignal::Ignored, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertSame(CircuitState::Open, $step->after->state);
        self::assertNull($step->after->probeToken);
        self::assertEquals($half->nextProbeAt, $step->after->nextProbeAt);
        self::assertSame(2, $step->after->consecutiveTrips);
        self::assertNull($step->change);

        $next = CircuitTransitions::acquire($step->after, $this->now, $this->settings, 'next');
        self::assertSame('next', $next->decision->probeToken);
    }

    public function test_a_stale_probe_result_changes_nothing(): void
    {
        foreach ([CircuitSignal::Success, CircuitSignal::Failure, CircuitSignal::Ignored] as $signal) {
            $other = CircuitTransitions::record($this->halfOpen(token: 'someone-else'), CircuitDecision::probe('probe-1'), $signal, $this->now, $this->settings);
            self::assertFalse($other->write, "{$signal->value}, another probe holds it");

            $closed = CircuitTransitions::record(new CircuitSnapshot, CircuitDecision::probe('probe-1'), $signal, $this->now, $this->settings);
            self::assertFalse($closed->write, "{$signal->value}, already closed");
        }
    }

    public function test_the_cycle_open_probe_fail_probe_succeed_ends_closed_with_the_counters_reset(): void
    {
        $row = new CircuitSnapshot(consecutiveFailures: 4);
        $now = $this->now;

        $step = CircuitTransitions::record($row, CircuitDecision::allow(4), CircuitSignal::Failure, $now, $this->settings);
        self::assertSame(CircuitState::Open, $step->after->state);

        $now = $this->now->modify('+60 seconds');
        $probe = CircuitTransitions::acquire($step->after, $now, $this->settings, 't1');
        self::assertSame('t1', $probe->decision->probeToken);

        $failed = CircuitTransitions::record($probe->after, $probe->decision, CircuitSignal::Failure, $now, $this->settings);
        self::assertSame(2, $failed->after->consecutiveTrips);

        $now = $now->modify('+120 seconds');
        $probe = CircuitTransitions::acquire($failed->after, $now, $this->settings, 't2');
        $closed = CircuitTransitions::record($probe->after, $probe->decision, CircuitSignal::Success, $now, $this->settings);

        self::assertSame(CircuitState::Closed, $closed->after->state);
        self::assertSame([0, 0], [$closed->after->consecutiveFailures, $closed->after->consecutiveTrips]);
        self::assertSame(180, $closed->change?->openSeconds);
    }
}
