<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxDeadLetterManager;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** Gives up on dead-lettered inbox messages for good. They are marked skipped and can never be replayed. */
final class InboxDiscardDeadLettersCommand extends InboxDeadLetterCommand
{
    use ReadsOptions;

    protected $signature = 'inbox:discard-dead-letters'.self::SHARED_OPTIONS;

    protected $description = 'Give up on dead-lettered inbox messages for good';

    protected function verb(): string
    {
        return 'discard';
    }

    protected function action(): \Closure
    {
        return static function (InboxDeadLetterManager $manager, TenantContext $tenant, array|InboxDeadLetterFilter $selection, string $actor, string $reason, int $limit): int {
            /** @var list<string>|InboxDeadLetterFilter $selection */
            return count($manager->discard($tenant, $selection, $actor, $reason, $limit));
        };
    }
}
