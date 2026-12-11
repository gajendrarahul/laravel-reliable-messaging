<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;

/** A lowercase dotted event name such as "order.placed". */
final readonly class EventType
{
    public const MAX_LENGTH = 150;

    private const PATTERN = '/\A[a-z0-9]+(?:[._-][a-z0-9]+)*\z/';

    /**
     * @throws InvalidOutboxableEvent
     */
    public function __construct(public string $value)
    {
        if (strlen($value) > self::MAX_LENGTH || preg_match(self::PATTERN, $value) !== 1) {
            throw InvalidOutboxableEvent::field(
                'eventType',
                'use lowercase letters and digits separated by ".", "_" or "-", at most '.self::MAX_LENGTH.' characters.',
            );
        }
    }
}
