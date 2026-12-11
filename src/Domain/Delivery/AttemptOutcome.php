<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

enum AttemptOutcome: string
{
    case Delivered = 'delivered';
    case TransientFailure = 'transient_failure';
    case PermanentFailure = 'permanent_failure';
    case SecurityFailure = 'security_failure';
    case ConfigurationFailure = 'configuration_failure';
    /** The worker never reported back; recovery wrote this. */
    case Abandoned = 'abandoned';

    public static function failure(FailureClass $class): self
    {
        return match ($class) {
            FailureClass::Transient => self::TransientFailure,
            FailureClass::Permanent => self::PermanentFailure,
            FailureClass::Security => self::SecurityFailure,
            FailureClass::Configuration => self::ConfigurationFailure,
        };
    }
}
