<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Security;

/**
 * A secret shared with a sender of inbound webhooks. It does not assume a format,
 * because other providers use other ones; the verifier that uses it checks that.
 * Printing, dumping, exporting or JSON-encoding it shows "[redacted]", and it cannot
 * be serialized or cloned. Only reveal() returns the value.
 */
final class InboundSecret implements \JsonSerializable, \Stringable
{
    private const REDACTED = '[redacted]';

    /**
     * Held outside the object, so var_export() and (array) casts have nothing to show.
     *
     * @var \WeakMap<self, string>|null
     */
    private static ?\WeakMap $values = null;

    public function __construct(#[\SensitiveParameter] string $secret)
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('An inbound secret cannot be empty.');
        }

        self::values()[$this] = $secret;
    }

    public function reveal(): string
    {
        return self::values()[$this];
    }

    public function __toString(): string
    {
        return self::REDACTED;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['secret' => self::REDACTED];
    }

    public function jsonSerialize(): string
    {
        return self::REDACTED;
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('An inbound secret cannot be serialized.');
    }

    public function __clone()
    {
        throw new \LogicException('An inbound secret cannot be cloned.');
    }

    /**
     * @return \WeakMap<self, string>
     */
    private static function values(): \WeakMap
    {
        if (self::$values === null) {
            /** @var \WeakMap<self, string> $values */
            $values = new \WeakMap;
            self::$values = $values;
        }

        return self::$values;
    }
}
