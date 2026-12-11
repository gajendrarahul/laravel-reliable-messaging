<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Testing;

use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;

/**
 * A transport that sends nothing, for tests. It answers 200 unless told
 * otherwise and remembers every request.
 *
 * Bind it yourself: $this->app->instance(TransportDriver::class, new FakeTransport);
 */
final class FakeTransport implements TransportDriver
{
    /** @var list<TransportRequest> */
    private array $requests = [];

    /** @var list<TransportResult> */
    private array $queued = [];

    /** @var (\Closure(TransportRequest): ?TransportResult)|null */
    private ?\Closure $handler = null;

    public function name(): string
    {
        return 'fake';
    }

    /** The next requests get these results, in order. */
    public function willReturn(TransportResult ...$results): self
    {
        $this->queued = [...$this->queued, ...array_values($results)];

        return $this;
    }

    /**
     * Runs on every request. A returned result is used; null falls back to the
     * queued results.
     *
     * @param  \Closure(TransportRequest): ?TransportResult  $handler
     */
    public function using(\Closure $handler): self
    {
        $this->handler = $handler;

        return $this;
    }

    public function send(TransportRequest $request): TransportResult
    {
        $this->requests[] = $request;

        return ($this->handler === null ? null : ($this->handler)($request))
            ?? array_shift($this->queued)
            ?? TransportResult::response(200);
    }

    /**
     * @return list<TransportRequest>
     */
    public function requests(): array
    {
        return $this->requests;
    }
}
