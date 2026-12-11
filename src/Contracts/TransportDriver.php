<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;

/**
 * Sends one delivery. LRM never calls it inside a database transaction.
 */
interface TransportDriver
{
    /** For example "http". */
    public function name(): string;

    /**
     * Returns every delivery outcome as a result. Throws only for programming
     * or configuration errors.
     */
    public function send(TransportRequest $request): TransportResult;
}
