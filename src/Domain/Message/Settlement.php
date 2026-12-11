<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

/** What settling a message found. */
final readonly class Settlement
{
    /**
     * @param  bool  $changed  whether the message's status is different now
     * @param  int  $deadDeliveries  how many of its deliveries are dead-lettered
     */
    public function __construct(
        public MessageStatus $status,
        public bool $changed,
        public int $deadDeliveries = 0,
        public ?string $correlationId = null,
    ) {}
}
