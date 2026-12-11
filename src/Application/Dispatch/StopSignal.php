<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

/**
 * A request to stop gracefully, from SIGTERM or SIGINT. Without the pcntl
 * extension the signals kill the process, and --max-time is the way to restart
 * workers cleanly.
 */
final class StopSignal
{
    private bool $requested = false;

    /** @var array<int, mixed> the handlers that were there before */
    private array $previous = [];

    private bool $previousAsync = false;

    public function request(): void
    {
        $this->requested = true;
    }

    public function requested(): bool
    {
        return $this->requested;
    }

    /**
     * @return bool false when signals cannot be handled
     */
    public function listen(): bool
    {
        if (! function_exists('pcntl_signal') || ! function_exists('pcntl_async_signals')) {
            return false;
        }

        $this->previousAsync = pcntl_async_signals(true);

        foreach ([SIGTERM, SIGINT] as $signal) {
            $this->previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (): void {
                $this->request();
            });
        }

        return true;
    }

    public function restore(): void
    {
        if ($this->previous === []) {
            return;
        }

        foreach ($this->previous as $signal => $handler) {
            pcntl_signal($signal, is_callable($handler) || is_int($handler) ? $handler : SIG_DFL);
        }

        pcntl_async_signals($this->previousAsync);
        $this->previous = [];
    }
}
