<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Circuit;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;

/**
 * The breaker's state machine, with no database. The SQL in `DbCircuitBreaker`
 * stores what this decides; the tests pin every row of the table in
 * docs/reliability/circuit-breaker.md here.
 */
final class CircuitTransitions
{
    /** A deferral never asks to be retried sooner than this while a probe is out. */
    private const MIN_PROBE_WAIT = 5;

    /**
     * @param  string  $token  the probe token to use if this caller wins the probe
     */
    public static function acquire(CircuitSnapshot $row, \DateTimeImmutable $now, CircuitSettings $settings, string $token): CircuitAcquisition
    {
        if ($row->state === CircuitState::Closed) {
            return new CircuitAcquisition(CircuitDecision::allow($row->consecutiveFailures), $row);
        }

        $openAndDue = $row->state === CircuitState::Open && self::reached($row->nextProbeAt, $now);
        $probeLost = $row->state === CircuitState::HalfOpen && $row->probeExpiresAt !== null && $row->probeExpiresAt < $now;

        if ($openAndDue || $probeLost) {
            return new CircuitAcquisition(CircuitDecision::probe($token), new CircuitSnapshot(
                CircuitState::HalfOpen,
                $row->consecutiveFailures,
                $row->consecutiveTrips,
                $row->openedAt,
                $row->nextProbeAt,
                $token,
                $now->modify("+{$settings->probeLeaseSeconds} seconds"),
                $row->lastFailureAt,
                $row->lastSuccessAt,
            ));
        }

        if ($row->state === CircuitState::Open) {
            return new CircuitAcquisition(CircuitDecision::defer(max(1, self::secondsUntil($row->nextProbeAt, $now)), DeferReason::CircuitOpen), $row);
        }

        return new CircuitAcquisition(
            CircuitDecision::defer(max(self::MIN_PROBE_WAIT, self::secondsUntil($row->probeExpiresAt, $now)), DeferReason::ProbeInProgress),
            $row,
        );
    }

    /**
     * @param  CircuitDecision  $decision  what acquire said when the delivery started
     */
    public static function record(CircuitSnapshot $row, CircuitDecision $decision, CircuitSignal $signal, \DateTimeImmutable $now, CircuitSettings $settings): CircuitStep
    {
        return $decision->probeToken === null
            ? self::recordAllowed($row, $signal, $now, $settings)
            : self::recordProbe($row, $decision->probeToken, $signal, $now, $settings);
    }

    private static function recordAllowed(CircuitSnapshot $row, CircuitSignal $signal, \DateTimeImmutable $now, CircuitSettings $settings): CircuitStep
    {
        if ($signal === CircuitSignal::Success) {
            // A healthy endpoint writes nothing.
            if ($row->state !== CircuitState::Closed || $row->consecutiveFailures === 0) {
                return new CircuitStep($row, false);
            }

            return new CircuitStep(self::with($row, consecutiveFailures: 0, lastSuccessAt: $now), true);
        }

        if ($signal !== CircuitSignal::Failure) {
            return new CircuitStep($row, false);
        }

        // Another worker has already opened it: only note the failure.
        if ($row->state !== CircuitState::Closed) {
            return new CircuitStep(self::with($row, lastFailureAt: $now), true);
        }

        $failures = $row->consecutiveFailures + 1;

        if ($failures < $settings->failureThreshold) {
            return new CircuitStep(self::with($row, consecutiveFailures: $failures, lastFailureAt: $now), true);
        }

        $next = $now->modify('+'.$settings->cooldownSeconds(1).' seconds');
        $open = new CircuitSnapshot(CircuitState::Open, $failures, 1, $now, $next, null, null, $now, $row->lastSuccessAt);

        return new CircuitStep($open, true, new CircuitChange(CircuitTransition::Opened, $failures, $next));
    }

    private static function recordProbe(CircuitSnapshot $row, string $token, CircuitSignal $signal, \DateTimeImmutable $now, CircuitSettings $settings): CircuitStep
    {
        // The probe's lease ran out and somebody else has taken over: this result is stale.
        if ($row->state !== CircuitState::HalfOpen || $row->probeToken !== $token) {
            return new CircuitStep($row, false);
        }

        if ($signal === CircuitSignal::Success || $signal === CircuitSignal::Reachable) {
            $closed = new CircuitSnapshot(CircuitState::Closed, 0, 0, null, null, null, null, $row->lastFailureAt, $now);
            $opened = $row->openedAt;

            return new CircuitStep($closed, true, new CircuitChange(
                CircuitTransition::Closed,
                0,
                null,
                $opened === null ? 0 : max(0, (int) round((float) $now->format('U.u') - (float) $opened->format('U.u'))),
            ));
        }

        if ($signal === CircuitSignal::Failure) {
            $trips = $row->consecutiveTrips + 1;
            $next = $now->modify('+'.$settings->cooldownSeconds($trips).' seconds');
            $open = new CircuitSnapshot(CircuitState::Open, $row->consecutiveFailures, $trips, $row->openedAt, $next, null, null, $now, $row->lastSuccessAt);

            return new CircuitStep($open, true, new CircuitChange(CircuitTransition::Opened, $row->consecutiveFailures, $next));
        }

        // Says nothing about the endpoint: give the probe back, so the next caller can take it now.
        return new CircuitStep(new CircuitSnapshot(
            CircuitState::Open,
            $row->consecutiveFailures,
            $row->consecutiveTrips,
            $row->openedAt,
            $row->nextProbeAt,
            null,
            null,
            $row->lastFailureAt,
            $row->lastSuccessAt,
        ), true);
    }

    private static function with(
        CircuitSnapshot $row,
        ?int $consecutiveFailures = null,
        ?\DateTimeImmutable $lastFailureAt = null,
        ?\DateTimeImmutable $lastSuccessAt = null,
    ): CircuitSnapshot {
        return new CircuitSnapshot(
            $row->state,
            $consecutiveFailures ?? $row->consecutiveFailures,
            $row->consecutiveTrips,
            $row->openedAt,
            $row->nextProbeAt,
            $row->probeToken,
            $row->probeExpiresAt,
            $lastFailureAt ?? $row->lastFailureAt,
            $lastSuccessAt ?? $row->lastSuccessAt,
        );
    }

    private static function reached(?\DateTimeImmutable $at, \DateTimeImmutable $now): bool
    {
        return $at === null || $at <= $now;
    }

    private static function secondsUntil(?\DateTimeImmutable $at, \DateTimeImmutable $now): int
    {
        return $at === null ? 0 : max(0, (int) ceil((float) $at->format('U.u') - (float) $now->format('U.u')));
    }
}
