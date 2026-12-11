<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** Gives up on dead letters for good. This cannot be undone. */
final class DiscardDeadLettersCommand extends DeadLetterCommand
{
    protected $signature = 'outbox:discard-dead-letters'.self::SHARED_OPTIONS;

    protected $description = 'Cancel dead-lettered deliveries so they are never sent (cannot be undone)';

    protected function verb(): string
    {
        return 'discard';
    }

    protected function action(): \Closure
    {
        return static function (DeadLetterManager $manager, TenantContext $tenant, array|DeadLetterFilter $selection, string $actor, string $reason, int $limit): array {
            /** @var list<DeliveryId>|DeadLetterFilter $selection */
            $result = $manager->discardOutbound($tenant, $selection, $actor, $reason, $limit);

            return [count($result->discarded), $result->skipped()];
        };
    }
}
