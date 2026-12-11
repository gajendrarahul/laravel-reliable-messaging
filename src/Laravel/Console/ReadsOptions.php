<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

/**
 * Typed access to command options. A bad value is an \InvalidArgumentException,
 * which the commands turn into exit code 2.
 *
 * @internal
 */
trait ReadsOptions
{
    private function integerOption(string $name, int $default): int
    {
        $value = $this->option($name);

        if ($value === null) {
            return $default;
        }

        if (! is_string($value) && ! is_int($value) || preg_match('/\A\d{1,9}\z/', (string) $value) !== 1) {
            throw new \InvalidArgumentException("Invalid option: --{$name} must be a whole number.");
        }

        return (int) $value;
    }

    private function textOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return list<string> the values of a repeatable option
     */
    private function listOption(string $name): array
    {
        $values = $this->option($name);

        return array_values(array_unique(array_filter(
            is_array($values) ? $values : [],
            static fn (mixed $value): bool => is_string($value) && $value !== '',
        )));
    }
}
