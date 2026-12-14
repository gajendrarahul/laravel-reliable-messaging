<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

/** What one health check found. It never holds a secret, a payload or a URL. */
final readonly class CheckResult
{
    public function __construct(
        public string $id,
        public HealthStatus $status,
        public int|float|string|null $value = null,
        public int|float|null $threshold = null,
        public ?string $unit = null,
        public ?string $detail = null,
    ) {}

    public static function ok(string $id, ?string $detail = null): self
    {
        return new self($id, HealthStatus::Ok, detail: $detail);
    }

    /**
     * @return array<string, int|float|string>
     */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'status' => $this->status->value,
            'value' => $this->value,
            'threshold' => $this->threshold,
            'unit' => $this->unit,
            'detail' => $this->detail,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
