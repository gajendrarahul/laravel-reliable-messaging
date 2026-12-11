<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan\Fixture\Signature;

final class Verifier
{
    private string $expectedSignature = '';

    /** @var array<int, string> */
    private array $signatures = [];

    public function loose(string $signature, string $given): bool
    {
        return $signature == $given;
    }

    public function strict(string $given): bool
    {
        return $this->expectedSignature === $given;
    }

    public function notEqual(string $given): bool
    {
        return $given !== $this->signatures[0];
    }

    public function looseNotEqual(string $providedSignature, string $given): bool
    {
        return $providedSignature != $given;
    }

    public function safe(string $signature, string $given): bool
    {
        return hash_equals($signature, $given);
    }

    public function nullCheck(?string $signature): bool
    {
        return $signature === null;
    }

    public function unrelated(string $a, string $b): bool
    {
        return $a === $b;
    }
}
