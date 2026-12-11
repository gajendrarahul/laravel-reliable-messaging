<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Psr\Log\AbstractLogger;

final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> "level message" */
    public array $lines = [];

    /**
     * @param  mixed  $level
     * @param  array<mixed>  $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = (is_string($level) ? $level : '?').' '.$message;
    }
}
