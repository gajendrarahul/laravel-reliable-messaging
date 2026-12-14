<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitSignal;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\OutcomeCounting;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OutcomeCountingTest extends TestCase
{
    public function test_a_delivery_is_a_success(): void
    {
        self::assertSame(CircuitSignal::Success, OutcomeCounting::signal(AttemptOutcome::Delivered, null));
    }

    #[DataProvider('failures')]
    public function test_network_and_server_trouble_counts_as_a_failure(string $code): void
    {
        self::assertSame(CircuitSignal::Failure, OutcomeCounting::signal(AttemptOutcome::TransientFailure, $code));
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        foreach (['http_408', 'http_425', 'http_429', 'http_500', 'http_502', 'http_503', 'http_504', 'http_5xx_other',
            'connect_timeout', 'request_timeout', 'connection_refused', 'connection_reset',
            'dns_temporary_failure', 'dns_nxdomain', 'tls_handshake_failed'] as $code) {
            yield $code => [$code];
        }
    }

    #[DataProvider('ignoredTransient')]
    public function test_a_transient_failure_that_is_not_the_endpoints_is_ignored(?string $code): void
    {
        self::assertSame(CircuitSignal::Ignored, OutcomeCounting::signal(AttemptOutcome::TransientFailure, $code));
    }

    /** @return iterable<string, array{?string}> */
    public static function ignoredTransient(): iterable
    {
        yield 'a bug in LRM' => ['internal_error'];
        yield 'an informational status' => ['http_1xx_unexpected'];
        yield 'an operator override of a 4xx' => ['http_409'];
        yield 'no code' => [null];
        yield 'an unknown code' => ['something_new'];
    }

    public function test_an_abandoned_attempt_is_ignored_whatever_its_code(): void
    {
        self::assertSame(CircuitSignal::Ignored, OutcomeCounting::signal(AttemptOutcome::Abandoned, 'lease_expired'));
        self::assertSame(CircuitSignal::Ignored, OutcomeCounting::signal(AttemptOutcome::Abandoned, 'connect_timeout'));
    }

    #[DataProvider('permanent4xx')]
    public function test_a_permanent_4xx_proves_the_endpoint_answered(string $code): void
    {
        self::assertSame(CircuitSignal::Reachable, OutcomeCounting::signal(AttemptOutcome::PermanentFailure, $code));
    }

    /** @return iterable<string, array{string}> */
    public static function permanent4xx(): iterable
    {
        foreach (['http_400', 'http_404', 'http_405', 'http_409', 'http_410', 'http_413', 'http_415', 'http_422', 'http_4xx_other'] as $code) {
            yield $code => [$code];
        }
    }

    public function test_other_permanent_failures_are_ignored(): void
    {
        foreach (['no_processor', 'deferral_expired', null, 'http_500'] as $code) {
            self::assertSame(CircuitSignal::Ignored, OutcomeCounting::signal(AttemptOutcome::PermanentFailure, $code));
        }
    }

    public function test_security_and_configuration_failures_are_ignored_even_for_a_4xx(): void
    {
        foreach (FailureCode::cases() as $code) {
            self::assertSame(CircuitSignal::Ignored, OutcomeCounting::signal(AttemptOutcome::SecurityFailure, $code->value), $code->value);
            self::assertSame(CircuitSignal::Ignored, OutcomeCounting::signal(AttemptOutcome::ConfigurationFailure, $code->value), $code->value);
        }
    }

    public function test_every_failure_code_has_a_decided_meaning(): void
    {
        // A new code must be added to one of the lists on purpose, not fall through by accident.
        $counted = [];

        foreach (FailureCode::cases() as $code) {
            if (OutcomeCounting::signal(AttemptOutcome::TransientFailure, $code->value) === CircuitSignal::Failure) {
                $counted[] = $code->value;
            }
        }

        self::assertCount(15, $counted);
    }
}
