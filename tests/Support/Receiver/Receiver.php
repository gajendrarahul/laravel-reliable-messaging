<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support\Receiver;

/**
 * Starts server.php as a separate process and reads what it received. It
 * answers as "receiver.test", a name that exists in no DNS: a request can only
 * reach it if the connection was pinned to its address.
 */
final class Receiver
{
    public const HOST = 'receiver.test';

    /**
     * @param  resource  $process
     */
    private function __construct(
        private $process,
        private readonly string $directory,
        public readonly int $port,
        public readonly bool $tls,
    ) {}

    /**
     * @param  string|null  $certificate  a PEM file with certificate and key; null = plain HTTP
     */
    public static function start(?string $certificate, string $address = '127.0.0.1'): self
    {
        $directory = sys_get_temp_dir().'/lrm-receiver-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);

        $process = proc_open(
            [PHP_BINARY, __DIR__.'/server.php', $directory, $address, (string) $certificate],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $directory.'/errors', 'w']],
            $pipes,
        );

        if ($process === false) {
            throw new \RuntimeException('The receiver could not be started.');
        }

        $deadline = microtime(true) + 10;

        while (! file_exists($directory.'/port')) {
            if (microtime(true) > $deadline || ! proc_get_status($process)['running']) {
                throw new \RuntimeException('The receiver did not start: '.file_get_contents($directory.'/errors'));
            }

            usleep(5000);
            clearstatcache();
        }

        return new self($process, $directory, (int) file_get_contents($directory.'/port'), $certificate !== null);
    }

    public function url(string $path = '/hook', string $host = self::HOST): string
    {
        return ($this->tls ? 'https' : 'http')."://{$host}:{$this->port}{$path}";
    }

    /**
     * @return list<ReceivedRequest> in the order they arrived
     *
     * @phpstan-impure more arrive between calls
     */
    public function requests(): array
    {
        $file = $this->directory.'/requests.jsonl';
        clearstatcache();
        $requests = [];

        foreach (file_exists($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            /** @var array{method: string, target: string, headers: array<string, string>, body: string} $request */
            $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $requests[] = new ReceivedRequest($request['method'], $request['target'], $request['headers'], (string) base64_decode($request['body'], true));
        }

        return $requests;
    }

    public function stop(): void
    {
        proc_terminate($this->process, SIGKILL);
        proc_close($this->process);

        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }
}
