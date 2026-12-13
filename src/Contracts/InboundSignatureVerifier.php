<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\VerificationResult;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;

/**
 * Checks who sent an inbound request. Bind your own implementation for a provider
 * that signs in its own way. An implementation must compare in constant time, check
 * the age of the request if the scheme has a timestamp, and never throw because of
 * what the sender wrote: a bad request is a rejected result.
 */
interface InboundSignatureVerifier
{
    public function verify(InboundRequest $request, SourceDefinition $source, InboundSecrets $secrets): VerificationResult;

    /** For example "standard_webhooks_v1". It is stored with the message. */
    public function method(): string;
}
