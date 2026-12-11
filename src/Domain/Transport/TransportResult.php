<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

/**
 * What happened to one request. A failed delivery is a result, not an exception.
 * The excerpt and error detail are as the transport saw them; they are redacted
 * before anything is stored.
 */
final readonly class TransportResult
{
    private function __construct(
        public TransportResultKind $kind,
        public ?int $httpStatus,
        public int $durationMs,
        public ?string $retryAfterRaw,
        public ?string $responseExcerpt,
        public bool $responseTruncated,
        public ?FailureCode $failureCode,
        public ?string $errorDetail,
    ) {}

    public static function response(
        int $httpStatus,
        int $durationMs = 0,
        ?string $retryAfterRaw = null,
        ?string $responseExcerpt = null,
        bool $responseTruncated = false,
    ): self {
        return new self(
            TransportResultKind::Response,
            $httpStatus,
            max(0, $durationMs),
            $retryAfterRaw,
            $responseExcerpt,
            $responseTruncated,
            null,
            null,
        );
    }

    /**
     * No usable response arrived.
     *
     * @param  FailureCode|null  $failureCode  the exact reason, when the transport knows it
     */
    public static function failed(
        TransportResultKind $kind,
        int $durationMs = 0,
        ?FailureCode $failureCode = null,
        ?string $errorDetail = null,
    ): self {
        if ($kind === TransportResultKind::Response) {
            throw new \InvalidArgumentException('A response needs a status code.');
        }

        return new self($kind, null, max(0, $durationMs), null, null, false, $failureCode, $errorDetail);
    }

    public function successful(): bool
    {
        return $this->httpStatus !== null && $this->httpStatus >= 200 && $this->httpStatus < 300;
    }
}
