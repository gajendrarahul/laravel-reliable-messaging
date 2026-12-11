<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

/** Why a delivery was postponed without using an attempt. */
enum DeferReason: string
{
    case EndpointDisabled = 'endpoint_disabled';
    case CircuitOpen = 'circuit_open';
    case ProbeInProgress = 'probe_in_progress';
    /** The tenant could not be activated, so nothing about the delivery was tried. */
    case TenantUnavailable = 'tenant_unavailable';
}
