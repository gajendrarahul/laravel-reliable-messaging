<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Testing;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;

/** A request as a sender would send it: the body, and the headers that sign it. */
final readonly class SignedInboxRequest
{
    /**
     * @param  array<string, string>  $headers  names in lower case
     */
    public function __construct(
        public string $body,
        public array $headers,
    ) {}

    /**
     * The same request as the verifier sees it.
     *
     * @param  array<string, string>  $routeParameters
     */
    public function inbound(string $path = '/webhooks/stripe', array $routeParameters = [], string $host = 'localhost'): InboundRequest
    {
        return new InboundRequest($host, $path, $routeParameters, $this->headers, $this->body);
    }

    /**
     * The same request with a header changed or taken away. The signature stays as it was.
     */
    public function with(string $header, ?string $value): self
    {
        $headers = $this->headers;

        if ($value === null) {
            unset($headers[strtolower($header)]);
        } else {
            $headers[strtolower($header)] = $value;
        }

        return new self($this->body, $headers);
    }

    /** The same signature on another body, which is how a tampered request looks. */
    public function withBody(string $body): self
    {
        return new self($body, $this->headers);
    }
}
