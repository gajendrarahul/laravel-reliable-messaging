<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

/** What happened to one request. A failed delivery is a result, not an exception. */
final readonly class TransportResult
{
    private function __construct(
        public TransportResultKind $kind,
        public ?int $httpStatus,
        public int $durationMs,
    ) {}

    public static function response(int $httpStatus, int $durationMs = 0): self
    {
        return new self(TransportResultKind::Response, $httpStatus, max(0, $durationMs));
    }

    /** No response arrived. */
    public static function failed(TransportResultKind $kind, int $durationMs = 0): self
    {
        if ($kind === TransportResultKind::Response) {
            throw new \InvalidArgumentException('A response needs a status code.');
        }

        return new self($kind, null, max(0, $durationMs));
    }

    public function successful(): bool
    {
        return $this->httpStatus !== null && $this->httpStatus >= 200 && $this->httpStatus < 300;
    }
}
