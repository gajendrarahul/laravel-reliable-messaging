<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Security\SignatureHeaders;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidSecret;

/**
 * Signs an outbound request. Bind your own implementation to use another scheme.
 */
interface SignatureSigner
{
    /**
     * @param  non-empty-list<SigningSecret>  $secrets  the current one first, then a previous one that still counts
     *
     * @throws InvalidSecret
     */
    public function sign(string $messageId, int $timestamp, string $body, array $secrets): SignatureHeaders;

    /** For example "standard_webhooks_v1". */
    public function scheme(): string;
}
