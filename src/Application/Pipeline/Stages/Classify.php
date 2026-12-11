<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Domain\Security\BasicRedactor;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;
use Gajendrarahul\ReliableMessaging\Domain\Transport\ResponseClassifier;
use Gajendrarahul\ReliableMessaging\Domain\Transport\RetryAfterParser;
use Psr\Log\LoggerInterface;

/**
 * Turns what happened into success or a classified failure, and cleans whatever
 * came from outside before it can be stored.
 */
final class Classify implements Stage
{
    private const MAX_ERROR_BYTES = 1000;

    public function __construct(
        private readonly ResponseClassifier $classifier,
        private readonly RetryAfterParser $retryAfter,
        private readonly BasicRedactor $redactor,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly int $excerptBytes,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        $state->failure = $state->refusal === null
            ? $this->classifier->classify($state->result())
            : $this->classifier->failure($state->refusal);

        // Not an error yet, but someone probably mistyped the host name.
        if ($state->failure?->code === FailureCode::DnsNxdomain) {
            $this->logger->warning('messaging.endpoint.host_not_found', [
                'tenant_id' => $state->tenant->tenantId,
                'endpoint_id' => $state->delivery->endpointId->value,
                'delivery_id' => $state->delivery->id->value,
            ]);
        }

        if ($state->result !== null) {
            $this->keep($state);
        }

        return null;
    }

    private function keep(DeliveryState $state): void
    {
        $result = $state->result();
        $signatures = isset($state->headers['webhook-signature']) ? [$state->headers['webhook-signature']] : [];

        if ($state->failure?->class === FailureClass::Transient) {
            $state->retryAfterSeconds = $this->retryAfter->parse($result->retryAfterRaw, $this->clock->now());
        }

        if ($result->responseExcerpt !== null && $this->excerptBytes > 0) {
            $state->responseExcerpt = $this->redactor->redact(
                $result->responseExcerpt,
                $this->excerptBytes,
                $state->secrets,
                $signatures,
                // A UTF-8 character can be up to 4 bytes, so a full excerpt may be a little short.
                $result->responseTruncated || strlen($result->responseExcerpt) > $this->excerptBytes - 4,
            );
        }

        if ($result->errorDetail !== null) {
            // The URL may carry a token in its path or query.
            $state->errorMessage = $this->redactor->redact(
                str_replace($state->endpoint()->url, '[url]', $result->errorDetail),
                self::MAX_ERROR_BYTES,
                $state->secrets,
                $signatures,
            );
        }
    }
}
