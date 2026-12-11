<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Http;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Receives a response body: keeps the start of it for the attempt history,
 * counts the rest, and stops the transfer once it is larger than allowed. Memory
 * use does not depend on what the receiver sends.
 *
 * @internal
 */
final class ResponseBuffer
{
    private int $received = 0;

    private string $start = '';

    private bool $overflowed = false;

    public function __construct(
        private readonly int $limit,
        private readonly int $keep,
    ) {}

    /** The sink Guzzle writes into. */
    public function sink(): StreamInterface
    {
        return FnStream::decorate(Utils::streamFor(''), ['write' => $this->write(...)]);
    }

    /**
     * @return int how much was taken; less than offered makes curl end the transfer
     */
    public function write(string $chunk): int
    {
        $room = max(0, $this->limit - $this->received);
        $taken = substr($chunk, 0, $room);
        $this->received += strlen($taken);

        if (strlen($this->start) < $this->keep) {
            $this->start .= substr($taken, 0, $this->keep - strlen($this->start));
        }

        if (strlen($chunk) > $room) {
            $this->overflowed = true;
        }

        return strlen($taken);
    }

    /** The first bytes of the body, as valid UTF-8. */
    public function excerpt(): string
    {
        return mb_strcut(mb_scrub($this->start, 'UTF-8'), 0, $this->keep, 'UTF-8');
    }

    public function overflowed(): bool
    {
        return $this->overflowed;
    }
}
