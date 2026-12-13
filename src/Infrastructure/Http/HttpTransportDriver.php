<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Http;

use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TransportMisconfigured;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResultKind as Kind;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;

/**
 * Sends a delivery as an HTTPS POST (docs/api/transport-contracts.md).
 *
 * It connects only to the pinned addresses, never follows a redirect, always
 * verifies the certificate, and ignores proxy environment variables.
 */
final class HttpTransportDriver implements TransportDriver
{
    private readonly Client $client;

    /**
     * @param  string|null  $proxy  with one, the proxy chooses the address, so nothing can be pinned
     * @param  string|null  $caBundle  null = the system's certificate authorities
     *
     * @throws TransportMisconfigured
     */
    public function __construct(
        private readonly ?string $proxy = null,
        private readonly ?string $caBundle = null,
    ) {
        if (! extension_loaded('curl')) {
            throw new TransportMisconfigured('The HTTP transport needs the PHP curl extension.');
        }

        // The curl handler is named on purpose: Guzzle's default stack sends
        // streamed requests through PHP streams, which ignore address pinning.
        // Keeping no idle handles means no connection or DNS entry made for one
        // request is ever used by another.
        $this->client = new Client([
            'handler' => HandlerStack::create(new CurlHandler(['handle_factory' => new CurlFactory(0)])),
        ]);
    }

    public function name(): string
    {
        return 'http';
    }

    public function send(TransportRequest $request): TransportResult
    {
        $protocols = $request->allowInsecureHttp ? ['https', 'http'] : ['https'];

        if (! in_array(strtolower((string) parse_url($request->url, PHP_URL_SCHEME)), $protocols, true)) {
            return TransportResult::failed(Kind::Blocked, 0, FailureCode::InsecureScheme);
        }

        $body = new ResponseBuffer($request->maxResponseBytes, $request->excerptBytes);
        $response = null;
        $connectedTo = null;
        $failure = null;
        $started = hrtime(true);

        try {
            $this->client->request('POST', $request->url, [
                'headers' => $request->headers + ['Accept-Encoding' => 'identity'],
                'body' => $request->body,
                'connect_timeout' => $request->connectTimeoutSeconds,
                'timeout' => $request->timeoutSeconds,
                'allow_redirects' => false,
                'http_errors' => false,
                'decode_content' => false,
                'expect' => false,
                'cookies' => false,
                // Never false.
                'verify' => $this->caBundle ?? true,
                // Always set, so HTTP_PROXY and friends are never picked up.
                'proxy' => $this->proxy ?? '',
                'protocols' => $protocols,
                'sink' => $body->sink(),
                'curl' => $this->curlOptions($request),
                'on_headers' => static function (ResponseInterface $received) use (&$response): void {
                    $response = $received;
                },
                'on_stats' => static function (TransferStats $stats) use (&$connectedTo): void {
                    $address = $stats->getHandlerStat('primary_ip');
                    $connectedTo = is_string($address) && $address !== '' ? $address : null;
                },
            ]);
        } catch (ConnectException|RequestException $e) {
            $failure = $e->getHandlerContext();
        }

        $durationMs = intdiv(hrtime(true) - $started, 1_000_000);

        // Defence in depth: whatever the library did, a connection to any other
        // address is a security failure and its answer is thrown away.
        if ($this->proxy === null && $connectedTo !== null && ! self::isOneOf($connectedTo, $request->pinnedAddresses)) {
            return TransportResult::failed(Kind::Blocked, $durationMs, FailureCode::SsrfPinMismatch);
        }

        // The status counts when the transfer finished, when an oversized body
        // made us end it, and when a 1xx was all the server had to say (curl
        // waits for a final answer, then reports an empty reply).
        if ($response !== null && ($failure === null || $body->overflowed() || $response->getStatusCode() < 200)) {
            $retryAfter = $response->getHeaderLine('Retry-After');
            $excerpt = $body->excerpt();

            return TransportResult::response(
                $response->getStatusCode(),
                $durationMs,
                $retryAfter === '' ? null : $retryAfter,
                $excerpt === '' ? null : $excerpt,
                $body->overflowed(),
            );
        }

        return self::failed($failure ?? [], $durationMs);
    }

    /**
     * @return array<int, mixed>
     */
    private function curlOptions(TransportRequest $request): array
    {
        $options = [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true];
        $host = strtolower((string) parse_url($request->url, PHP_URL_HOST));

        // An address written in the URL is connected to as it is; only names need pinning. The URL is the
        // guard's own (UrlPolicy), so an address is either four plain numbers or in brackets.
        if ($this->proxy === null && ! str_starts_with($host, '[') && preg_match('/\A\d{1,3}(?:\.\d{1,3}){3}\z/', $host) !== 1) {
            $addresses = array_map(
                static fn (string $address): string => str_contains($address, ':') ? "[{$address}]" : $address,
                $request->pinnedAddresses,
            );
            $options[CURLOPT_RESOLVE] = ["{$host}:{$request->port}:".implode(',', $addresses)];
        }

        return $options;
    }

    /**
     * @param  non-empty-list<string>  $addresses
     */
    private static function isOneOf(string $address, array $addresses): bool
    {
        // Compared as bytes: one IPv6 address can be written many ways.
        return in_array(inet_pton($address), array_map(inet_pton(...), $addresses), true);
    }

    /**
     * @param  array<array-key, mixed>  $context  curl's account of what happened
     */
    private static function failed(array $context, int $durationMs): TransportResult
    {
        $errno = $context['errno'] ?? null;
        $detail = $context['error'] ?? null;

        // No curl error number: Guzzle refused the URL before connecting.
        if (! is_int($errno)) {
            return TransportResult::failed(Kind::Blocked, $durationMs, FailureCode::InvalidUrl);
        }

        // False when the connection (TCP and TLS) never completed.
        $connected = ($context['pretransfer_time'] ?? 0) > 0;

        [$kind, $code] = match ($errno) {
            CURLE_OPERATION_TIMEDOUT => [
                Kind::Timeout,
                $connected ? FailureCode::RequestTimeout : FailureCode::ConnectTimeout,
            ],
            CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_RESOLVE_PROXY => [Kind::DnsFailed, FailureCode::DnsTemporaryFailure],
            CURLE_COULDNT_CONNECT => [Kind::ConnectFailed, FailureCode::ConnectionRefused],
            CURLE_SSL_CONNECT_ERROR => [Kind::TlsFailed, FailureCode::TlsHandshakeFailed],
            // 60 covers an untrusted or expired certificate and a wrong host name;
            // 51, 83, 90 and 91 are the other ways verification can fail.
            60, 51, 83, 90, 91 => [Kind::TlsFailed, FailureCode::TlsCertificateInvalid],
            // Once connected, "unsupported protocol" means the answer was not HTTP.
            CURLE_UNSUPPORTED_PROTOCOL, CURLE_URL_MALFORMAT => $connected
                ? [Kind::ProtocolError, FailureCode::ConnectionReset]
                : [Kind::Blocked, FailureCode::InvalidUrl],
            default => [Kind::ProtocolError, FailureCode::ConnectionReset],
        };

        return TransportResult::failed($kind, $durationMs, $code, is_string($detail) && $detail !== '' ? $detail : null);
    }
}
