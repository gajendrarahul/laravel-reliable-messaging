<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxDeadLetterManager;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** Puts dead-lettered inbox messages back in the queue. Their history is kept. */
final class InboxRetryDeadLettersCommand extends InboxDeadLetterCommand
{
    use ReadsOptions;

    protected $signature = 'inbox:retry-dead-letters'.self::SHARED_OPTIONS.'
        {--attempt-budget= : Further runs each one gets (default inbox.max_attempts)}
        {--spread=0 : Seconds to stagger them over}';

    protected $description = 'Process dead-lettered inbox messages again';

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

        return static function (InboxDeadLetterManager $manager, TenantContext $tenant, array|InboxDeadLetterFilter $selection, string $actor, string $reason, int $limit) use ($budget, $spread): int {
            /** @var list<string>|InboxDeadLetterFilter $selection */
            return count($manager->replay($tenant, $selection, $actor, $reason, $budget, $spread, $limit));
        };
    }
}
