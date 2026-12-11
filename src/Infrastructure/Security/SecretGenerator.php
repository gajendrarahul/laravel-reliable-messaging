<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Security;

use Gajendrarahul\ReliableMessaging\Contracts\SecretGenerator as SecretGeneratorContract;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;

final class SecretGenerator implements SecretGeneratorContract
{
    public function generate(): SigningSecret
    {
        return new SigningSecret('whsec_'.base64_encode(random_bytes(32)));
    }
}
