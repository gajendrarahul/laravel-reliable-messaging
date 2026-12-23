<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;

/**
 * A configured inbound source (docs/api/inbox-api.md, "Source definition"). It holds no
 * secret: those come from an InboundSecretProvider.
 */
final readonly class SourceDefinition
{
    public const STANDARD_WEBHOOKS = 'standard_webhooks_v1';

    /** The most a key may hold: the column is varchar(191). */
    public const MAX_KEY_LENGTH = 191;

    private const NAME_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,99}\z/';

    private const HEADER_PATTERN = '/\A[a-z0-9][a-z0-9-]{0,99}\z/';

    private const PATH_PATTERN = '/\A[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+){0,9}\z/';

    private const TENANT_ID_PATTERN = '/\A[A-Za-z0-9._:-]{1,64}\z/';

    /**
     * @param  string  $verifier  "standard_webhooks_v1" or the class of an InboundSignatureVerifier
     * @param  list<string>  $storeHeaders  lower case names; sensitive ones are never kept
     */
    public function __construct(
        public string $name,
        public string $verifier = self::STANDARD_WEBHOOKS,
        public IdempotencyStrategy $idempotency = IdempotencyStrategy::Header,
        public string $idempotencyWhere = 'webhook-id',
        public ?ValueLocation $eventType = null,
        public TenantFrom $tenantFrom = TenantFrom::Route,
        public ?string $fixedTenant = null,
        public int $maxAttempts = 12,
        public array $storeHeaders = ['content-type', 'user-agent'],
        /** The host accepts that a request signed for one tenant also verifies for the others. */
        public bool $secretsSharedByTenants = false,
    ) {}

    /**
     * Reads one entry of "inbox.sources". Checks its shape; whether the verifier class
     * exists and whether secrets are available is checked where the container is known.
     *
     * @throws InvalidConfiguration naming the key
     */
    public static function fromConfig(string $name, mixed $config, int $defaultMaxAttempts): self
    {
        $at = static fn (string $key): string => "inbox.sources.{$name}.{$key}";

        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw InvalidConfiguration::forKey("inbox.sources.{$name}", 'a source name is 1 to 100 letters, digits, "_", "." or "-", and starts with a letter or digit.');
        }

        if (! is_array($config)) {
            throw InvalidConfiguration::forKey("inbox.sources.{$name}", 'must be an array.');
        }

        $verifier = $config['verifier'] ?? null;
        if (! is_string($verifier) || trim($verifier) === '') {
            // There is no "none": nothing unverified is ever stored.
            throw InvalidConfiguration::forKey($at('verifier'), 'a source needs a verifier: "'.self::STANDARD_WEBHOOKS.'" or the class of an InboundSignatureVerifier. There is no way to turn verification off.');
        }

        [$idempotency, $idempotencyWhere] = self::idempotency($config['idempotency'] ?? null, $at('idempotency'));

        $maxAttempts = $config['max_attempts'] ?? $defaultMaxAttempts;
        if (! is_int($maxAttempts) || $maxAttempts < 1 || $maxAttempts > 50) {
            throw InvalidConfiguration::forKey($at('max_attempts'), 'must be a whole number from 1 to 50.');
        }

        $shared = $config['secrets_shared_by_tenants'] ?? false;
        if (! is_bool($shared)) {
            throw InvalidConfiguration::forKey($at('secrets_shared_by_tenants'), 'must be true or false.');
        }

        [$tenantFrom, $fixedTenant] = self::tenant($config['tenant'] ?? 'route', $at('tenant'));

        return new self(
            name: $name,
            verifier: trim($verifier),
            idempotency: $idempotency,
            idempotencyWhere: $idempotencyWhere,
            eventType: self::eventTypeLocation($config['event_type'] ?? null, $at('event_type')),
            tenantFrom: $tenantFrom,
            fixedTenant: $fixedTenant,
            maxAttempts: $maxAttempts,
            storeHeaders: self::headers($config['store_headers'] ?? ['content-type', 'user-agent'], $at('store_headers')),
            secretsSharedByTenants: $shared,
        );
    }

    /**
     * @return array{IdempotencyStrategy, string}
     */
    private static function idempotency(mixed $value, string $key): array
    {
        if (! is_array($value) || ! is_string($value['strategy'] ?? null)) {
            throw InvalidConfiguration::forKey($key, 'name a strategy: ["strategy" => "header"|"payload_path"|"body_hash", ...]. There is no default, so that a body hash is never chosen by accident.');
        }

        $strategy = IdempotencyStrategy::tryFrom($value['strategy']);

        if ($strategy === null) {
            throw InvalidConfiguration::forKey("{$key}.strategy", 'use "header", "payload_path" or "body_hash".');
        }

        return match ($strategy) {
            IdempotencyStrategy::Header => [$strategy, self::headerName($value['header'] ?? null, "{$key}.header")],
            IdempotencyStrategy::PayloadPath => [$strategy, self::path($value['path'] ?? null, "{$key}.path")],
            IdempotencyStrategy::BodyHash => [$strategy, ''],
        };
    }

    private static function eventTypeLocation(mixed $value, string $key): ?ValueLocation
    {
        if ($value === null) {
            return null;
        }

        $from = is_array($value) && is_string($value['from'] ?? null) ? ValueFrom::tryFrom($value['from']) : null;

        if (! is_array($value) || $from === null) {
            throw InvalidConfiguration::forKey($key, 'use null, ["from" => "payload_path", "path" => "type"] or ["from" => "header", "header" => "x-event"].');
        }

        return match ($from) {
            ValueFrom::Header => new ValueLocation($from, self::headerName($value['header'] ?? null, "{$key}.header")),
            ValueFrom::PayloadPath => new ValueLocation($from, self::path($value['path'] ?? null, "{$key}.path")),
        };
    }

    /**
     * @return array{TenantFrom, ?string}
     */
    private static function tenant(mixed $value, string $key): array
    {
        if ($value === 'route') {
            return [TenantFrom::Route, null];
        }

        if ($value === 'host') {
            return [TenantFrom::Host, null];
        }

        if (is_string($value) && str_starts_with($value, 'fixed:') && preg_match(self::TENANT_ID_PATTERN, substr($value, 6)) === 1) {
            return [TenantFrom::Fixed, substr($value, 6)];
        }

        throw InvalidConfiguration::forKey($key, 'use "route", "host" or "fixed:<tenant id>".');
    }

    /**
     * @return list<string>
     */
    private static function headers(mixed $value, string $key): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw InvalidConfiguration::forKey($key, 'must be a list of header names.');
        }

        $names = [];

        foreach ($value as $name) {
            $names[] = self::headerName($name, $key);
        }

        return array_values(array_unique($names));
    }

    private static function headerName(mixed $value, string $key): string
    {
        $name = is_string($value) ? strtolower(trim($value)) : '';

        if (preg_match(self::HEADER_PATTERN, $name) !== 1) {
            throw InvalidConfiguration::forKey($key, 'a header name is letters, digits and "-".');
        }

        return $name;
    }

    private static function path(mixed $value, string $key): string
    {
        if (! is_string($value) || preg_match(self::PATH_PATTERN, $value) !== 1) {
            throw InvalidConfiguration::forKey($key, 'a path is names joined by ".", such as "id" or "data.object.id" (at most 10 levels).');
        }

        return $value;
    }
}
