<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Circuit;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;

/** Which outcomes count towards the breaker (docs/reliability/circuit-breaker.md, "What counts"). */
final class OutcomeCounting
{
    /** Transient codes that mean the endpoint, or the way to it, is unwell. */
    private const FAILURES = [
        FailureCode::Http408, FailureCode::Http425, FailureCode::Http429,
        FailureCode::Http500, FailureCode::Http502, FailureCode::Http503, FailureCode::Http504, FailureCode::Http5xxOther,
        FailureCode::ConnectTimeout, FailureCode::RequestTimeout,
        FailureCode::ConnectionRefused, FailureCode::ConnectionReset,
        FailureCode::DnsTemporaryFailure, FailureCode::DnsNxdomain,
        FailureCode::TlsHandshakeFailed,
    ];

    /** Permanent codes that prove the endpoint answered. */
    private const REACHABLE = [
        FailureCode::Http400, FailureCode::Http404, FailureCode::Http405, FailureCode::Http409, FailureCode::Http410,
        FailureCode::Http413, FailureCode::Http415, FailureCode::Http422, FailureCode::Http4xxOther,
    ];

    public static function signal(AttemptOutcome $outcome, ?string $failureCode): CircuitSignal
    {
        $code = $failureCode === null ? null : FailureCode::tryFrom($failureCode);

        return match ($outcome) {
            AttemptOutcome::Delivered => CircuitSignal::Success,
            AttemptOutcome::TransientFailure => in_array($code, self::FAILURES, true) ? CircuitSignal::Failure : CircuitSignal::Ignored,
            AttemptOutcome::PermanentFailure => in_array($code, self::REACHABLE, true) ? CircuitSignal::Reachable : CircuitSignal::Ignored,
            AttemptOutcome::SecurityFailure, AttemptOutcome::ConfigurationFailure, AttemptOutcome::Abandoned => CircuitSignal::Ignored,
        };
    }
}
