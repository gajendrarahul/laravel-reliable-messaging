<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Psr\Log\AbstractLogger;

final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> "level message" */
    public array $lines = [];

    /** @var list<string> everything that was logged, with the context, as text */
    public array $everything = [];

    /**
     * @param  mixed  $level
     * @param  array<mixed>  $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = (is_string($level) ? $level : '?').' '.$message;
        $this->everything[] = (is_string($level) ? $level : '?').' '.$message.' '.print_r(self::plain($context, 0), true);
    }

    /**
     * The context as a log formatter writes it: an exception is its class, message and place (and its
     * previous exception), never the arguments of its trace, and any other object is its class name.
     * print_r() of a raw exception walks the trace arguments when zend.exception_ignore_args is off,
     * which is php-cli's default without a php.ini, and can run into gigabytes.
     */
    private static function plain(mixed $value, int $depth): mixed
    {
        if ($value instanceof \Throwable) {
            return [
                'exception' => $value::class,
                'message' => $value->getMessage(),
                'at' => $value->getFile().':'.$value->getLine(),
                'previous' => $value->getPrevious() === null ? null : self::plain($value->getPrevious(), $depth + 1),
            ];
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        if (is_object($value)) {
            return $value::class;
        }

        if (is_array($value)) {
            return $depth > 6 ? '[...]' : array_map(static fn (mixed $item): mixed => self::plain($item, $depth + 1), $value);
        }

        return $value;
    }
}
