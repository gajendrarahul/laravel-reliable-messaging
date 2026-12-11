<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Fixture;

use Illuminate\Support\Str;

/**
 * Deliberate layer violation: the Domain layer must not depend on Illuminate.
 * This file is never autoloaded; deptrac and LayerTest only parse it.
 */
final class ImportsIlluminate
{
    public function slug(string $value): string
    {
        return Str::slug($value);
    }
}
