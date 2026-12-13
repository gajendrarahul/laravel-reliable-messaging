<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Contracts\EndpointRepository;
use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Contracts\SignatureSigner;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\SecretDecryptionFailed;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;

/**
 * Signs with the endpoint's current secret, and with the previous one while a
 * rotation's overlap lasts, decrypted for this attempt only. A secret that cannot
 * be read means nothing is sent: there is no unsigned mode.
 */
final class Sign implements Stage
{
    public function __construct(
        private readonly EndpointRepository $endpoints,
        private readonly SecretCipher $cipher,
        private readonly SignatureSigner $signer,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        $stored = $this->endpoints->signingSecret($state->tenant, $state->delivery->endpointId)
            ?? throw new \LogicException('The delivery refers to an endpoint that does not exist.');
        $state->secretVersion = $stored->version;

        try {
            // The current one first: receivers that read only one signature read that one.
            $secrets = [$this->cipher->decrypt($stored->ciphertext)];

            if ($stored->previousCiphertext !== null) {
                $secrets[] = $this->cipher->decrypt($stored->previousCiphertext);
            }

            $signature = $this->signer->sign($state->message()->id->value, $state->timestamp(), $state->body(), $secrets);
        } catch (SecretDecryptionFailed|InvalidSecret) {
            $state->refusal = FailureCode::SecretDecryptFailed;

            return null;
        }

        $state->secrets = $secrets;
        $state->headers = [...$state->headers, ...$signature->headers];

        return null;
    }
}
