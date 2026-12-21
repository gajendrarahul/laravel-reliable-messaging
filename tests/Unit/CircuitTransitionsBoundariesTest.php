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

/**
 * The edges of CircuitTransitionsTest: the instant a probe counts as lost, how a fraction of a second
 * is rounded, which transitions write, which timestamp wins, and the exact cooldowns.
 */
final class CircuitTransitionsBoundariesTest extends TestCase
{
    private CircuitSettings $settings;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->settings = new CircuitSettings(true, 5, 60, 900, 120);
        $this->now = new \DateTimeImmutable('2026-01-01 12:00:00.000000', new \DateTimeZone('UTC'));
    }

    private function at(string $offset): \DateTimeImmutable
    {
        return $this->now->modify($offset);
    }

    public function test_a_probe_is_lost_only_after_its_lease_ended(): void
    {
        $halfOpen = fn (?\DateTimeImmutable $expires): CircuitSnapshot => new CircuitSnapshot(CircuitState::HalfOpen, 5, 1, $this->at('-300 seconds'), $this->at('-10 seconds'), 'probe-1', $expires);

        $atTheInstant = CircuitTransitions::acquire($halfOpen($this->now), $this->now, $this->settings, 'new');
        self::assertNull($atTheInstant->decision->probeToken, 'the lease has not ended at the instant it ends');
        self::assertSame(DeferReason::ProbeInProgress, $atTheInstant->decision->reason);

        $justAfter = CircuitTransitions::acquire($halfOpen($this->at('-1 microsecond')), $this->now, $this->settings, 'new');
        self::assertSame('new', $justAfter->decision->probeToken);

        $unknown = CircuitTransitions::acquire($halfOpen(null), $this->now, $this->settings, 'new');
        self::assertNull($unknown->decision->probeToken, 'a probe with no end time is not taken over');
    }

    public function test_a_taken_over_probe_gets_a_new_lease_from_now(): void
    {
        $lost = new CircuitSnapshot(CircuitState::HalfOpen, 5, 2, $this->at('-300 seconds'), $this->at('-10 seconds'), 'old', $this->at('-5 seconds'), $this->at('-20 seconds'), $this->at('-900 seconds'));

        $after = CircuitTransitions::acquire($lost, $this->now, $this->settings, 'new')->after;

        self::assertEquals($this->at('+120 seconds'), $after->probeExpiresAt);
        self::assertSame(2, $after->consecutiveTrips);
        self::assertEquals($this->at('-300 seconds'), $after->openedAt);
        self::assertEquals($this->at('-20 seconds'), $after->lastFailureAt);
        self::assertEquals($this->at('-900 seconds'), $after->lastSuccessAt);
    }

    public function test_a_wait_is_rounded_up_and_never_below_the_minimum(): void
    {
        $open = fn (string $nextProbe): CircuitSnapshot => new CircuitSnapshot(CircuitState::Open, 5, 1, null, $this->at($nextProbe));

        self::assertSame(2, CircuitTransitions::acquire($open('+1200 milliseconds'), $this->now, $this->settings, 'new')->decision->deferSeconds);
        self::assertSame(1, CircuitTransitions::acquire($open('+1 second'), $this->now, $this->settings, 'new')->decision->deferSeconds);
        self::assertSame(1, CircuitTransitions::acquire($open('+1 millisecond'), $this->now, $this->settings, 'new')->decision->deferSeconds);

        $probing = fn (string $expires): CircuitSnapshot => new CircuitSnapshot(CircuitState::HalfOpen, 5, 1, null, $this->at('-10 seconds'), 'p', $this->at($expires));
        self::assertSame(8, CircuitTransitions::acquire($probing('+7500 milliseconds'), $this->now, $this->settings, 'new')->decision->deferSeconds);
        self::assertSame(DeferReason::ProbeInProgress, CircuitTransitions::acquire($probing('+7500 milliseconds'), $this->now, $this->settings, 'new')->decision->reason);
    }

    public function test_a_failure_below_the_threshold_writes_and_stamps_it(): void
    {
        $row = new CircuitSnapshot(CircuitState::Closed, 3, 0, null, null, null, null, $this->at('-100 seconds'), $this->at('-50 seconds'));

        $step = CircuitTransitions::record($row, CircuitDecision::allow(3), CircuitSignal::Failure, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertNull($step->change);
        self::assertSame(4, $step->after->consecutiveFailures);
        self::assertEquals($this->now, $step->after->lastFailureAt, 'the new failure, not the old one');
        self::assertEquals($this->at('-50 seconds'), $step->after->lastSuccessAt);
    }

    public function test_the_failure_that_reaches_the_threshold_opens_the_circuit_for_the_first_cooldown(): void
    {
        $row = new CircuitSnapshot(CircuitState::Closed, 4, 0, null, null, null, null, $this->at('-100 seconds'), $this->at('-50 seconds'));

        $step = CircuitTransitions::record($row, CircuitDecision::allow(4), CircuitSignal::Failure, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertSame(CircuitState::Open, $step->after->state);
        self::assertSame(5, $step->after->consecutiveFailures);
        self::assertSame(1, $step->after->consecutiveTrips);
        self::assertEquals($this->now, $step->after->openedAt);
        self::assertEquals($this->at('+60 seconds'), $step->after->nextProbeAt);
        self::assertEquals($this->at('-50 seconds'), $step->after->lastSuccessAt);
        self::assertNotNull($step->change);
        self::assertSame(CircuitTransition::Opened, $step->change->transition);
        self::assertSame(5, $step->change->consecutiveFailures);
        self::assertEquals($this->at('+60 seconds'), $step->change->nextProbeAt);
    }

    public function test_a_failure_on_a_circuit_somebody_else_opened_only_notes_the_failure(): void
    {
        $row = new CircuitSnapshot(CircuitState::Open, 5, 1, $this->at('-5 seconds'), $this->at('+55 seconds'), null, null, $this->at('-5 seconds'), $this->at('-500 seconds'));

        $step = CircuitTransitions::record($row, CircuitDecision::allow(2), CircuitSignal::Failure, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertNull($step->change);
        self::assertEquals($this->now, $step->after->lastFailureAt);
        self::assertSame(CircuitState::Open, $step->after->state);
        self::assertEquals($this->at('-500 seconds'), $step->after->lastSuccessAt);
    }

    public function test_a_success_that_clears_failures_writes_and_stamps_it(): void
    {
        $row = new CircuitSnapshot(CircuitState::Closed, 3, 0, null, null, null, null, $this->at('-100 seconds'), $this->at('-50 seconds'));

        $step = CircuitTransitions::record($row, CircuitDecision::allow(3), CircuitSignal::Success, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertSame(0, $step->after->consecutiveFailures);
        self::assertEquals($this->now, $step->after->lastSuccessAt, 'the new success, not the old one');
        self::assertEquals($this->at('-100 seconds'), $step->after->lastFailureAt);
    }

    public function test_a_successful_probe_closes_and_reports_how_long_it_was_open(): void
    {
        $halfOpen = fn (?\DateTimeImmutable $openedAt): CircuitSnapshot => new CircuitSnapshot(CircuitState::HalfOpen, 5, 2, $openedAt, $this->at('-10 seconds'), 'probe-1', $this->at('+100 seconds'), $this->at('-12 seconds'), $this->at('-900 seconds'));
        $probe = CircuitDecision::probe('probe-1');

        $step = CircuitTransitions::record($halfOpen($this->at('-90400 milliseconds')), $probe, CircuitSignal::Success, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertSame(CircuitState::Closed, $step->after->state);
        self::assertSame(0, $step->after->consecutiveFailures);
        self::assertSame(0, $step->after->consecutiveTrips);
        self::assertNull($step->after->openedAt);
        self::assertNull($step->after->nextProbeAt);
        self::assertEquals($this->at('-12 seconds'), $step->after->lastFailureAt);
        self::assertEquals($this->now, $step->after->lastSuccessAt);
        self::assertNotNull($step->change);
        self::assertSame(CircuitTransition::Closed, $step->change->transition);
        self::assertSame(0, $step->change->consecutiveFailures);
        self::assertNull($step->change->nextProbeAt);
        self::assertSame(90, $step->change->openSeconds, 'rounded to the nearest second');

        $rounded = CircuitTransitions::record($halfOpen($this->at('-90600 milliseconds')), $probe, CircuitSignal::Reachable, $this->now, $this->settings);
        self::assertNotNull($rounded->change);
        self::assertSame(91, $rounded->change->openSeconds);

        $unknown = CircuitTransitions::record($halfOpen(null), $probe, CircuitSignal::Success, $this->now, $this->settings);
        self::assertNotNull($unknown->change);
        self::assertSame(0, $unknown->change->openSeconds);
    }

    public function test_a_failed_probe_opens_again_for_the_next_cooldown(): void
    {
        $row = new CircuitSnapshot(CircuitState::HalfOpen, 5, 2, $this->at('-300 seconds'), $this->at('-10 seconds'), 'probe-1', $this->at('+100 seconds'), $this->at('-70 seconds'), $this->at('-900 seconds'));

        $step = CircuitTransitions::record($row, CircuitDecision::probe('probe-1'), CircuitSignal::Failure, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertSame(CircuitState::Open, $step->after->state);
        self::assertSame(3, $step->after->consecutiveTrips);
        self::assertEquals($this->at('+'.$this->settings->cooldownSeconds(3).' seconds'), $step->after->nextProbeAt);
        self::assertEquals($this->at('-300 seconds'), $step->after->openedAt);
        self::assertEquals($this->now, $step->after->lastFailureAt);
        self::assertEquals($this->at('-900 seconds'), $step->after->lastSuccessAt);
        self::assertNotNull($step->change);
        self::assertSame(CircuitTransition::Opened, $step->change->transition);
        self::assertSame(5, $step->change->consecutiveFailures);
    }

    public function test_a_probe_that_learned_nothing_gives_the_probe_back_and_keeps_everything_else(): void
    {
        $row = new CircuitSnapshot(CircuitState::HalfOpen, 5, 2, $this->at('-300 seconds'), $this->at('-10 seconds'), 'probe-1', $this->at('+100 seconds'), $this->at('-70 seconds'), $this->at('-900 seconds'));

        $step = CircuitTransitions::record($row, CircuitDecision::probe('probe-1'), CircuitSignal::Ignored, $this->now, $this->settings);

        self::assertTrue($step->write);
        self::assertNull($step->change);
        self::assertSame(CircuitState::Open, $step->after->state);
        self::assertNull($step->after->probeToken);
        self::assertNull($step->after->probeExpiresAt);
        self::assertSame(2, $step->after->consecutiveTrips);
        self::assertEquals($this->at('-10 seconds'), $step->after->nextProbeAt);
        self::assertEquals($this->at('-70 seconds'), $step->after->lastFailureAt);
        self::assertEquals($this->at('-900 seconds'), $step->after->lastSuccessAt);
    }

    public function test_the_default_decision_carries_no_failures(): void
    {
        self::assertSame(0, CircuitDecision::allow()->consecutiveFailures);
        self::assertSame(7, CircuitDecision::allow(7)->consecutiveFailures);
        self::assertSame(0, CircuitDecision::probe('p')->consecutiveFailures);
    }
}
