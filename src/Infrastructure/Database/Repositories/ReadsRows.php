<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

/**
 * Typed access to database rows, which arrive differently from each engine.
 *
 * @internal
 */
trait ReadsRows
{
    /**
     * @param  array<array-key, mixed>  $row
     */
    private function text(array $row, string $column): string
    {
        return $this->nullableText($row, $column)
            ?? throw new \UnexpectedValueException("Column {$column} is unexpectedly NULL.");
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function nullableText(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function integer(array $row, string $column): int
    {
        return (int) $this->text($row, $column);
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function nullableInteger(array $row, string $column): ?int
    {
        $value = $this->nullableText($row, $column);

        return $value === null ? null : (int) $value;
    }

    /**
     * PostgreSQL returns booleans, MySQL returns 0 or 1.
     *
     * @param  array<array-key, mixed>  $row
     */
    private function boolean(array $row, string $column): bool
    {
        return in_array($row[$column] ?? null, [true, 1, '1', 't'], true);
    }

    /**
     * PostgreSQL returns an offset; MySQL returns bare UTC.
     *
     * @param  array<array-key, mixed>  $row
     */
    private function time(array $row, string $column): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');

        return (new \DateTimeImmutable($this->text($row, $column), $utc))->setTimezone($utc);
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function nullableTime(array $row, string $column): ?\DateTimeImmutable
    {
        return $this->nullableText($row, $column) === null ? null : $this->time($row, $column);
    }
}
