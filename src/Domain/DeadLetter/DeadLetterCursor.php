<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\DeadLetter;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;

/**
 * Where a page of dead letters ended: the next one starts after this delivery in
 * (dead_lettered_at, id) order. Callers treat the text form as opaque.
 */
final readonly class DeadLetterCursor
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        public \DateTimeImmutable $deadLetteredAt,
        public DeliveryId $id,
    ) {}

    public function encode(): string
    {
        $time = $this->deadLetteredAt->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);

        return rtrim(strtr(base64_encode($time.'|'.$this->id->value), '+/', '-_'), '=');
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function decode(string $cursor): self
    {
        $parts = explode('|', (string) base64_decode(strtr($cursor, '-_', '+/'), true));
        $time = count($parts) === 2
            ? \DateTimeImmutable::createFromFormat('!'.self::FORMAT, $parts[0], new \DateTimeZone('UTC'))
            : false;

        if ($time === false) {
            throw new \InvalidArgumentException('This is not a cursor from a previous page.');
        }

        return new self($time, new DeliveryId($parts[1]));
    }
}
