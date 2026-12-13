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
        $this->everything[] = (is_string($level) ? $level : '?').' '.$message.' '.print_r($context, true);
    }
}
