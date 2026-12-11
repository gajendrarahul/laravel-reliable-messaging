<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

/** The transport cannot send anything at all, for example because ext-curl is missing. */
final class TransportMisconfigured extends ConfigurationException {}
