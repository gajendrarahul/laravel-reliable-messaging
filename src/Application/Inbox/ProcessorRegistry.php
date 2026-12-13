<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

use Gajendrarahul\ReliableMessaging\Contracts\InboxProcessor;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;

/**
 * Finds the processor for a message: the one named for its source and event
 * type, else the source's "*", else none. The config's validation has already
 * checked that each class exists and is an InboxProcessor.
 */
final class ProcessorRegistry
{
    public const FALLBACK = '*';

    /**
     * @param  array<string, array<string, class-string>>  $processors  source => [event type or "*" => class]
     * @param  \Closure(class-string): object  $factory  builds a fresh instance each time
     */
    public function __construct(
        private readonly array $processors,
        private readonly \Closure $factory,
    ) {}

    /**
     * @return class-string|null
     */
    public function classFor(string $source, ?string $eventType): ?string
    {
        $forSource = $this->processors[$source] ?? [];

        if ($eventType !== null && isset($forSource[$eventType])) {
            return $forSource[$eventType];
        }

        return $forSource[self::FALLBACK] ?? null;
    }

    /**
     * A new instance, because processors are stateless and must not keep anything between messages.
     *
     * @param  class-string  $class
     */
    public function make(string $class): InboxProcessor
    {
        $processor = ($this->factory)($class);

        if (! $processor instanceof InboxProcessor) {
            throw new InvalidConfiguration("The processor {$class} does not implement ".InboxProcessor::class.'.');
        }

        return $processor;
    }
}
