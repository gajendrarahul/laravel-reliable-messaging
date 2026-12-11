<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline;

use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitDecision;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointView;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageRecord;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Domain\Transport\Classification;
use Gajendrarahul\ReliableMessaging\Domain\Transport\Destination;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;

/**
 * What the stages have learned about one delivery so far. It lives only as long
 * as one run of the pipeline, and so does anything secret in it.
 */
final class DeliveryState
{
    public ?MessageRecord $message = null;

    public ?EndpointView $endpoint = null;

    public ?CircuitDecision $circuit = null;

    /** The attempt number, once the attempt has begun. */
    public ?int $attempt = null;

    /** The request body, once built. */
    public ?string $body = null;

    /** The time written into the request, which the signature covers. */
    public ?int $timestamp = null;

    /** @var array<string, string> */
    public array $headers = [];

    /** @var list<SigningSecret> kept only so they can be removed from the response */
    public array $secrets = [];

    public ?int $secretVersion = null;

    public ?Destination $destination = null;

    /** Set when something rules out sending at all. */
    public ?FailureCode $refusal = null;

    public ?TransportResult $result = null;

    /** Why the attempt failed; null after classification means it succeeded. */
    public ?Classification $failure = null;

    public ?int $retryAfterSeconds = null;

    /** Redacted, safe to store. */
    public ?string $responseExcerpt = null;

    /** Redacted, safe to store. */
    public ?string $errorMessage = null;

    public function __construct(
        public readonly TenantContext $tenant,
        public readonly LeasedDelivery $delivery,
        public readonly string $workerId,
    ) {}

    public function message(): MessageRecord
    {
        return $this->message ?? throw new \LogicException('The message has not been loaded.');
    }

    public function endpoint(): EndpointView
    {
        return $this->endpoint ?? throw new \LogicException('The endpoint has not been loaded.');
    }

    public function attempt(): int
    {
        return $this->attempt ?? throw new \LogicException('No attempt has begun.');
    }

    public function body(): string
    {
        return $this->body ?? throw new \LogicException('The request has not been built.');
    }

    public function timestamp(): int
    {
        return $this->timestamp ?? throw new \LogicException('The request has not been built.');
    }

    public function destination(): Destination
    {
        return $this->destination ?? throw new \LogicException('The destination has not been checked.');
    }

    public function result(): TransportResult
    {
        return $this->result ?? throw new \LogicException('Nothing has been sent.');
    }

    public function report(DeliveryResult $result, bool $internalError = false): DeliveryReport
    {
        return new DeliveryReport(
            $result,
            $this->delivery,
            $this->attempt,
            $this->result?->httpStatus,
            $this->result->durationMs ?? 0,
            $internalError,
        );
    }
}
