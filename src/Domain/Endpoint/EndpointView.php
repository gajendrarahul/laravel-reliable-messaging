<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Endpoint;

use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;

/** A stored endpoint. It never carries the secret. Times are UTC. */
final readonly class EndpointView
{
    /**
     * @param  list<string>  $eventTypes
     */
    public function __construct(
        public EndpointId $id,
        public string $tenantId,
        public string $name,
        public string $url,
        public bool $enabled,
        public array $eventTypes,
        public int $secretVersion,
        public ?\DateTimeImmutable $previousSecretExpiresAt,
        public ?int $timeoutSeconds,
        public ?int $connectTimeoutSeconds,
        public ?int $maxAttempts,
        public bool $allowInsecureHttp,
        public int $configVersion,
        public ?\DateTimeImmutable $archivedAt,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {}

    public function definition(): EndpointDefinition
    {
        return new EndpointDefinition(
            $this->name,
            $this->url,
            $this->eventTypes,
            $this->timeoutSeconds,
            $this->connectTimeoutSeconds,
            $this->maxAttempts,
            $this->allowInsecureHttp,
            $this->enabled,
        );
    }
}
