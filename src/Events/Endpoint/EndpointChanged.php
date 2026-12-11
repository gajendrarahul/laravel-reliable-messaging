<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Endpoint;

/** Dispatched after an endpoint is created or changed. Never carries the secret or URL. */
final readonly class EndpointChanged
{
    public ?string $correlationId;

    public ?string $workerId;

    /**
     * @param  string  $change  created, updated, enabled, disabled, archived or secret_rotated
     */
    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public string $endpointId,
        public string $change,
        public string $actor,
        public int $configVersion,
    ) {
        $this->correlationId = null;
        $this->workerId = null;
    }
}
