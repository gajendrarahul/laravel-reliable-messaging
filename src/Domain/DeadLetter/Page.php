<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\DeadLetter;

/**
 * Part of a longer list.
 *
 * @template T
 */
final readonly class Page
{
    /**
     * @param  list<T>  $items
     * @param  string|null  $nextCursor  pass it back to get the next page; null on the last one
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
