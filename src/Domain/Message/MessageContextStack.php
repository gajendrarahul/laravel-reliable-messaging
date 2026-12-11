<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

/**
 * Contexts pushed by nested withContext() calls. Bound per request or job, so
 * one request's context never reaches another.
 */
final class MessageContextStack
{
    /** @var list<MessageContext> */
    private array $contexts = [];

    public function current(): ?MessageContext
    {
        return $this->contexts === [] ? null : $this->contexts[count($this->contexts) - 1];
    }

    /**
     * Runs $callback with $context current, and restores the previous context
     * even when the callback throws.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function run(MessageContext $context, callable $callback): mixed
    {
        $this->contexts[] = $context;

        try {
            return $callback();
        } finally {
            array_pop($this->contexts);
        }
    }
}
