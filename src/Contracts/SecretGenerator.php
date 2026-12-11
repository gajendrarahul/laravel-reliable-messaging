<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;

/**
 * @internal
 */
interface SecretGenerator
{
    public function generate(): SigningSecret;
}
