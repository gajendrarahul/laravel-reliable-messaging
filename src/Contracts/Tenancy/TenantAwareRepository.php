<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts\Tenancy;

/**
 * Marker. Every public method's FIRST parameter must be TenantContext
 * (enforced by a PHPStan rule).
 *
 * @internal
 */
interface TenantAwareRepository {}
