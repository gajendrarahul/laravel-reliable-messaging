<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan\Fixture\Sql\Domain;

final class InnocentStrings
{
    public function text(): string
    {
        // Words that only resemble the keywords must not trigger the rule.
        return 'Wait for updates, skipped items, conflicts on retries and UTC timestamps.';
    }
}
