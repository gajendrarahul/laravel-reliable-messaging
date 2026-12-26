<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Endpoint;

/**
 * The fields to change on an existing endpoint. Immutable.
 *
 *     EndpointChanges::none()->withUrl($url)->withTimeoutSeconds(null)
 *
 * Passing null to a timeout or attempt limit returns it to the configured default.
 */
final readonly class EndpointChanges
{
    /**
     * @param  array<string, mixed>  $changes  property name => new value
     */
    private function __construct(
        private array $changes,
    ) {}

    public static function none(): self
    {
        return new self([]);
    }

    public function withName(string $name): self
    {
        return $this->with('name', $name);
    }

    public function withUrl(string $url): self
    {
        return $this->with('url', $url);
    }

    /**
     * @param  array<array-key, string>  $eventTypes
     */
    public function withEventTypes(array $eventTypes): self
    {
        return $this->with('eventTypes', $eventTypes);
    }

    public function withTimeoutSeconds(?int $seconds): self
    {
        return $this->with('timeoutSeconds', $seconds);
    }

    public function withConnectTimeoutSeconds(?int $seconds): self
    {
        return $this->with('connectTimeoutSeconds', $seconds);
    }

    public function withMaxAttempts(?int $attempts): self
    {
        return $this->with('maxAttempts', $attempts);
    }

    public function withAllowInsecureHttp(bool $allow): self
    {
        return $this->with('allowInsecureHttp', $allow);
    }

    /**
     * @return list<string> the names of the changed properties
     */
    public function fields(): array
    {
        return array_keys($this->changes);
    }

    public function applyTo(EndpointDefinition $current): EndpointDefinition
    {
        /** @var array{name?: string, url?: string, eventTypes?: array<array-key, string>, timeoutSeconds?: int|null, connectTimeoutSeconds?: int|null, maxAttempts?: int|null, allowInsecureHttp?: bool} $changes */
        $changes = $this->changes;

        return new EndpointDefinition(
            name: $changes['name'] ?? $current->name,
            url: $changes['url'] ?? $current->url,
            eventTypes: $changes['eventTypes'] ?? $current->eventTypes,
            timeoutSeconds: array_key_exists('timeoutSeconds', $changes) ? $changes['timeoutSeconds'] : $current->timeoutSeconds,
            connectTimeoutSeconds: array_key_exists('connectTimeoutSeconds', $changes) ? $changes['connectTimeoutSeconds'] : $current->connectTimeoutSeconds,
            maxAttempts: array_key_exists('maxAttempts', $changes) ? $changes['maxAttempts'] : $current->maxAttempts,
            allowInsecureHttp: $changes['allowInsecureHttp'] ?? $current->allowInsecureHttp,
            enabled: $current->enabled,
        );
    }

    private function with(string $field, mixed $value): self
    {
        return new self([...$this->changes, $field => $value]);
    }
}
