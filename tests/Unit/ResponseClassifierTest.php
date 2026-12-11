<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;
use Gajendrarahul\ReliableMessaging\Domain\Transport\ResponseClassifier;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResultKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResponseClassifierTest extends TestCase
{
    /**
     * The failure catalog of docs/reliability/failure-handling.md, row by row.
     *
     * @return array<string, array{string, string}> code, class
     */
    public static function catalog(): array
    {
        $rows = [
            'transient' => [
                'http_408', 'http_425', 'http_429', 'http_500', 'http_502', 'http_503', 'http_504', 'http_5xx_other',
                'http_1xx_unexpected', 'connect_timeout', 'request_timeout', 'connection_refused', 'connection_reset',
                'dns_temporary_failure', 'dns_nxdomain', 'tls_handshake_failed',
            ],
            'permanent' => [
                'http_400', 'http_404', 'http_405', 'http_409', 'http_410', 'http_413', 'http_415', 'http_422', 'http_4xx_other',
            ],
            'security' => [
                'http_401', 'http_403', 'tls_certificate_invalid', 'ssrf_blocked_ip', 'ssrf_blocked_port', 'ssrf_pin_mismatch',
            ],
            'configuration' => ['redirect_not_followed', 'insecure_scheme', 'invalid_url', 'secret_decrypt_failed'],
        ];
        $catalog = [];

        foreach ($rows as $class => $codes) {
            foreach ($codes as $code) {
                $catalog[$code] = [$code, $class];
            }
        }

        return $catalog;
    }

    #[DataProvider('catalog')]
    public function test_every_code_has_its_documented_class(string $code, string $class): void
    {
        $failure = (new ResponseClassifier)->failure(FailureCode::from($code));

        self::assertSame([$code, $class], [$failure->code->value, $failure->class->value]);
    }

    public function test_the_catalog_above_lists_every_code(): void
    {
        $listed = array_keys(self::catalog());
        $defined = array_column(FailureCode::cases(), 'value');
        sort($listed);
        sort($defined);

        self::assertSame($defined, $listed);
    }

    public function test_every_status_maps_to_exactly_one_outcome(): void
    {
        $classifier = new ResponseClassifier;

        for ($status = 100; $status <= 599; $status++) {
            $failure = $classifier->classify(TransportResult::response($status));

            if ($status >= 200 && $status < 300) {
                self::assertNull($failure, "{$status} is a success.");

                continue;
            }

            self::assertNotNull($failure, "{$status} is a failure.");

            [$class, $code] = match (true) {
                $status < 200 => [FailureClass::Transient, 'http_1xx_unexpected'],
                $status < 400 => [FailureClass::Configuration, 'redirect_not_followed'],
                $status === 401, $status === 403 => [FailureClass::Security, "http_{$status}"],
                in_array($status, [408, 425, 429, 500, 502, 503, 504], true) => [FailureClass::Transient, "http_{$status}"],
                in_array($status, [400, 404, 405, 409, 410, 413, 415, 422], true) => [FailureClass::Permanent, "http_{$status}"],
                $status < 500 => [FailureClass::Permanent, 'http_4xx_other'],
                default => [FailureClass::Transient, 'http_5xx_other'],
            };

            self::assertSame([$class, $code], [$failure->class, $failure->code->value], (string) $status);
        }
    }

    public function test_a_status_beyond_the_defined_ones_is_retried(): void
    {
        self::assertSame(FailureCode::Http5xxOther, (new ResponseClassifier)->classify(TransportResult::response(999))?->code);
    }

    public function test_the_reason_the_transport_gives_is_used(): void
    {
        $result = TransportResult::failed(TransportResultKind::Timeout, 0, FailureCode::ConnectTimeout);

        self::assertSame(FailureCode::ConnectTimeout, (new ResponseClassifier)->classify($result)?->code);
    }

    /**
     * @return array<string, array{TransportResultKind, FailureCode}>
     */
    public static function bareKinds(): array
    {
        return [
            'connect_failed' => [TransportResultKind::ConnectFailed, FailureCode::ConnectionRefused],
            'timeout' => [TransportResultKind::Timeout, FailureCode::RequestTimeout],
            'tls_failed' => [TransportResultKind::TlsFailed, FailureCode::TlsHandshakeFailed],
            'dns_failed' => [TransportResultKind::DnsFailed, FailureCode::DnsTemporaryFailure],
            'blocked' => [TransportResultKind::Blocked, FailureCode::SsrfBlockedIp],
            'protocol_error' => [TransportResultKind::ProtocolError, FailureCode::ConnectionReset],
        ];
    }

    /** A host's own transport may say only what kind of thing went wrong. */
    #[DataProvider('bareKinds')]
    public function test_a_kind_without_a_reason_still_gets_a_code(TransportResultKind $kind, FailureCode $expected): void
    {
        self::assertSame($expected, (new ResponseClassifier)->classify(TransportResult::failed($kind))?->code);
    }
}
