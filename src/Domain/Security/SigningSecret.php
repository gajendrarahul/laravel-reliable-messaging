<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Security;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidSecret;

/**
 * A webhook signing secret. Printing, dumping, exporting or JSON-encoding it
 * shows "[redacted]", and it cannot be serialized (into a queue, a cache...).
 * Only reveal() returns the value.
 */
final class SigningSecret implements \JsonSerializable, \Stringable
{
    private const REDACTED = '[redacted]';

    private const PATTERN = '/\Awhsec_([A-Za-z0-9+\/]+={0,2})\z/';

    /**
     * Held outside the object, so var_export() and (array) casts have nothing to show.
     *
     * @var \WeakMap<self, string>|null
     */
    private static ?\WeakMap $values = null;

    /**
     * @throws InvalidSecret
     */
    public function __construct(#[\SensitiveParameter] string $secret)
    {
        $key = preg_match(self::PATTERN, $secret, $match) === 1
            ? base64_decode($match[1], true)
            : false;

        if ($key === false || strlen($key) < 24 || strlen($key) > 64) {
            throw new InvalidSecret;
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
        throw new \LogicException('A signing secret cannot be serialized.');
    }

    public function __clone()
    {
        throw new \LogicException('A signing secret cannot be cloned.');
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
