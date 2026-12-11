<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Audit;

/** An operator action worth keeping. Never put secrets in any of these fields. */
final readonly class AuditEntry
{
    /**
     * @param  string  $action  for example "endpoint.created"
     * @param  array<string, mixed>|null  $context  for example previous values
     */
    public function __construct(
        public string $action,
        public string $subjectType,
        public string $subjectId,
        public string $actor,
        public ?string $reason = null,
        public ?array $context = null,
    ) {}
}
