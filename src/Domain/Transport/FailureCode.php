<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

/**
 * Why an outbound attempt failed. The values are stored and documented, so they
 * never change (docs/reliability/failure-handling.md, "Failure catalog").
 */
enum FailureCode: string
{
    case Http400 = 'http_400';
    case Http401 = 'http_401';
    case Http403 = 'http_403';
    case Http404 = 'http_404';
    case Http405 = 'http_405';
    case Http408 = 'http_408';
    case Http409 = 'http_409';
    case Http410 = 'http_410';
    case Http413 = 'http_413';
    case Http415 = 'http_415';
    case Http422 = 'http_422';
    case Http425 = 'http_425';
    case Http429 = 'http_429';
    case Http500 = 'http_500';
    case Http502 = 'http_502';
    case Http503 = 'http_503';
    case Http504 = 'http_504';
    case Http4xxOther = 'http_4xx_other';
    case Http5xxOther = 'http_5xx_other';
    case Http1xxUnexpected = 'http_1xx_unexpected';
    case RedirectNotFollowed = 'redirect_not_followed';
    case ConnectTimeout = 'connect_timeout';
    case RequestTimeout = 'request_timeout';
    case ConnectionRefused = 'connection_refused';
    case ConnectionReset = 'connection_reset';
    case DnsTemporaryFailure = 'dns_temporary_failure';
    case DnsNxdomain = 'dns_nxdomain';
    case TlsHandshakeFailed = 'tls_handshake_failed';
    case TlsCertificateInvalid = 'tls_certificate_invalid';
    case SsrfBlockedIp = 'ssrf_blocked_ip';
    case SsrfBlockedPort = 'ssrf_blocked_port';
    case SsrfPinMismatch = 'ssrf_pin_mismatch';
    case InsecureScheme = 'insecure_scheme';
    case InvalidUrl = 'invalid_url';
    case SecretDecryptFailed = 'secret_decrypt_failed';
}
