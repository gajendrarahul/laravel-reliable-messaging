<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** Puts dead letters back in the queue. Their attempt history is kept. */
final class RetryDeadLettersCommand extends DeadLetterCommand
{
    use ReadsOptions;

    protected $signature = 'outbox:retry-dead-letters'.self::SHARED_OPTIONS.'
        {--attempt-budget= : Further attempts each one gets (default retry.max_attempts)}
        {--spread=0 : Seconds to stagger them over, so the receiver is not flooded}';

    protected $description = 'Send dead-lettered deliveries again';

    protected function verb(): string
    {
        return 'replay';
    }

    protected function action(): \Closure
    {
        $budget = $this->textOption('attempt-budget') === null ? null : $this->integerOption('attempt-budget', 0);

        if ($budget !== null && ($budget < 1 || $budget > DeadLetterManager::MAX_ATTEMPT_BUDGET)) {
            throw new \InvalidArgumentException('Invalid option: --attempt-budget must be between 1 and '.DeadLetterManager::MAX_ATTEMPT_BUDGET.'.');
        }

        $spread = $this->integerOption('spread', 0);

        if ($spread > DeadLetterManager::MAX_SPREAD_SECONDS) {
            throw new \InvalidArgumentException('Invalid option: --spread must be at most '.DeadLetterManager::MAX_SPREAD_SECONDS.' seconds.');
        }

        return static function (DeadLetterManager $manager, TenantContext $tenant, array|DeadLetterFilter $selection, string $actor, string $reason, int $limit) use ($budget, $spread): array {
            /** @var list<DeliveryId>|DeadLetterFilter $selection */
            $result = $manager->replayOutbound($tenant, $selection, $actor, $reason, $budget, $spread, $limit);

            return [count($result->replayed), $result->skipped()];
        };
    }
}
