<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;

/**
 * @internal
 */
interface Stage
{
    /**
     * @return DeliveryReport|null a report ends the pipeline; null passes on to the next stage
     */
    public function handle(DeliveryState $state): ?DeliveryReport;
}
