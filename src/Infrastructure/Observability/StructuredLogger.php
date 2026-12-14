<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Observability;

use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Psr\Log\LogLevel;

/**
 * Every log line LRM writes passes through here (docs/observability/logging.md).
 * It adds `messaging.direction`, raises a successful delivery to INFO when the
 * configuration asks for it, shortens a lease token to the 8 characters the
 * catalog allows, and drops any key that could carry a secret or a payload even
 * if a caller passed one by mistake. A failing log channel never reaches the
 * caller.
 */
final class StructuredLogger implements LoggerInterface
{
    use LoggerTrait;

    /** Keys that are never written, whatever the caller meant. */
    public const NEVER_LOGGED = ['secret', 'signature', 'authorization', 'password', 'token', 'payload', 'body', 'headers', 'cookie'];

    private const SUCCEEDED = 'messaging.delivery.succeeded';

    public function __construct(
        private readonly LoggerInterface $delegate,
        private readonly bool $successAtInfo = false,
    ) {}

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $message = (string) $message;

        if ($message === self::SUCCEEDED && $this->successAtInfo && $level === LogLevel::DEBUG) {
            $level = LogLevel::INFO;
        }

        try {
            $this->delegate->log($level, $message, self::context($message, $context));
        } catch (\Throwable) {
            // Logging must not change what a delivery does.
        }
    }

    /**
     * @param  array<array-key, mixed>  $context
     * @return array<array-key, mixed>
     */
    public static function context(string $message, array $context): array
    {
        $clean = [];

        foreach ($context as $key => $value) {
            $name = strtolower((string) $key);

            foreach (self::NEVER_LOGGED as $forbidden) {
                if (str_contains($name, $forbidden) && ! self::isMeasure($name, $value)) {
                    continue 2;
                }
            }

            if ($name === 'lease' && is_string($value)) {
                $value = substr($value, 0, 8);
            }

            $clean[$key] = $value;
        }

        $clean['messaging.direction'] ??= self::direction($message);

        return $clean;
    }

    /** A number under a name that says it is a size or a count: `payload_bytes` is how big, not what. */
    private static function isMeasure(string $name, mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && preg_match('/_(bytes|count|size|length|seconds|ms)$/', $name) === 1;
    }

    public static function direction(string $message): string
    {
        if (str_contains($message, 'inbox')) {
            return 'inbound';
        }

        foreach (['messaging.delivery', 'messaging.circuit', 'messaging.endpoint', 'messaging.lease', 'messaging.settle'] as $prefix) {
            if (str_starts_with($message, $prefix)) {
                return 'outbound';
            }
        }

        return 'system';
    }
}
