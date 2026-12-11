<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointView;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageRecord;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;

/** What the stages have learned about one delivery so far. */
final class DeliveryState
{
    public ?MessageRecord $message = null;

    public ?EndpointView $endpoint = null;

    /** The attempt number, once the attempt has begun. */
    public ?int $attempt = null;

    public ?TransportResult $result = null;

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
