<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** What storing a request did: kept it, or found that it was already there. */
final readonly class IngestResult
{
    public function __construct(
        /** The id of the stored row; for a duplicate, the first request's. */
        public string $id,
        public bool $inserted,
        public int $duplicateCount,
        /** False when a duplicate carried a different body from the stored one. */
        public bool $payloadMatches,
    ) {}
}
