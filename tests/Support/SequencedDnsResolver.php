<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;

/**
 * A name server that changes its answer: the first call gets the first list, the
 * second call the second list, and so on. The last list repeats. This is what a
 * DNS rebinding attacker controls.
 */
final class SequencedDnsResolver implements DnsResolver
{
    public int $calls = 0;

    /** @var list<list<string>> */
    private array $answers;

    /**
     * @param  list<string>  ...$answers
     */
    public function __construct(array ...$answers)
    {
        $this->answers = array_values($answers);
    }

    public function resolve(string $host): array
    {
        $answer = $this->answers[min($this->calls, count($this->answers) - 1)];
        $this->calls++;

        return $answer;
    }
}
