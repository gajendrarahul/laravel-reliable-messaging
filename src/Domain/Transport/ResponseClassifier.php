<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/**
 * The one place that decides what an outbound result means
 * (docs/reliability/failure-handling.md). Pure.
 */
final class ResponseClassifier
{
    /**
     * @param  array<int, FailureClass>  $statusOverrides  retry.status_overrides: what a status means here instead
     */
    public function __construct(
        private readonly array $statusOverrides = [],
    ) {}

    /**
     * @return Classification|null null for a successful delivery
     */
    public function classify(TransportResult $result): ?Classification
    {
        if ($result->successful()) {
            return null;
        }

        if ($result->httpStatus === null) {
            return $this->failure($result->failureCode ?? self::codeForKind($result->kind));
        }

        $failure = $this->failure(self::codeForStatus($result->httpStatus));
        $override = $this->statusOverrides[$result->httpStatus] ?? null;

        // The code still says what happened; only what to do about it changes.
        return $override === null ? $failure : new Classification($override, $failure->code);
    }

    /** What a status that is not a success means unless it has been overridden. */
    public static function defaultClassFor(int $status): FailureClass
    {
        return self::classOf(self::codeForStatus($status));
    }

    /** For a failure found before anything was sent. */
    public function failure(FailureCode $code): Classification
    {
        return new Classification(self::classOf($code), $code);
    }

    private static function codeForStatus(int $status): FailureCode
    {
        return match (true) {
            $status < 200 => FailureCode::Http1xxUnexpected,
            $status >= 300 && $status < 400 => FailureCode::RedirectNotFollowed,
            // The named statuses have codes of their own.
            $status >= 400 && $status < 500 => FailureCode::tryFrom("http_{$status}") ?? FailureCode::Http4xxOther,
            // 500 and above. A status past 599 is a broken server, not a rejection.
            default => FailureCode::tryFrom("http_{$status}") ?? FailureCode::Http5xxOther,
        };
    }

    /** For a transport that does not say exactly what went wrong. */
    private static function codeForKind(TransportResultKind $kind): FailureCode
    {
        return match ($kind) {
            TransportResultKind::ConnectFailed => FailureCode::ConnectionRefused,
            TransportResultKind::Timeout => FailureCode::RequestTimeout,
            TransportResultKind::TlsFailed => FailureCode::TlsHandshakeFailed,
            TransportResultKind::DnsFailed => FailureCode::DnsTemporaryFailure,
            TransportResultKind::Blocked => FailureCode::SsrfBlockedIp,
            TransportResultKind::ProtocolError, TransportResultKind::Response => FailureCode::ConnectionReset,
        };
    }

    private static function classOf(FailureCode $code): FailureClass
    {
        return match ($code) {
            FailureCode::Http408,
            FailureCode::Http425,
            FailureCode::Http429,
            FailureCode::Http500,
            FailureCode::Http502,
            FailureCode::Http503,
            FailureCode::Http504,
            FailureCode::Http5xxOther,
            FailureCode::Http1xxUnexpected,
            FailureCode::ConnectTimeout,
            FailureCode::RequestTimeout,
            FailureCode::ConnectionRefused,
            FailureCode::ConnectionReset,
            FailureCode::DnsTemporaryFailure,
            // Transient, so a DNS mistake can still be fixed before the retries run out.
            FailureCode::DnsNxdomain,
            FailureCode::TlsHandshakeFailed => FailureClass::Transient,

            FailureCode::Http400,
            FailureCode::Http404,
            FailureCode::Http405,
            FailureCode::Http409,
            FailureCode::Http410,
            FailureCode::Http413,
            FailureCode::Http415,
            FailureCode::Http422,
            FailureCode::Http4xxOther => FailureClass::Permanent,

            FailureCode::Http401,
            FailureCode::Http403,
            FailureCode::TlsCertificateInvalid,
            FailureCode::SsrfBlockedIp,
            FailureCode::SsrfBlockedPort,
            FailureCode::SsrfPinMismatch => FailureClass::Security,

            FailureCode::RedirectNotFollowed,
            FailureCode::InsecureScheme,
            FailureCode::InvalidUrl,
            FailureCode::SecretDecryptFailed => FailureClass::Configuration,
        };
    }
}
