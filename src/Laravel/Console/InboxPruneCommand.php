<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxPruner;
use Gajendrarahul\ReliableMessaging\Application\Operations\DatabaseScopes;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Illuminate\Console\Command;

/**
 * Safe to schedule. Exit codes: 0 done (also when time ran out), 1 database
 * error, 2 bad options, 3 unsupported database.
 */
final class InboxPruneCommand extends Command
{
    use SelectsTenants;

    protected $signature = 'inbox:prune
        {--processed-days= : Delete messages that finished more than this many days ago (default retention.inbox_processed_days)}
        {--chunk=1000 : Messages deleted per transaction}
        {--sleep-ms=50 : Pause between transactions}
        {--max-runtime=300 : Stop after this many seconds}
        {--dry-run : Count what would be deleted, and delete nothing}
        {--tenant=* : Only these tenants}
        {--all-tenants : Every tenant}';

    protected $description = 'Delete old processed inbox messages and their history';

    public function handle(): int
    {
        try {
            $settings = $this->laravel->make(Settings::class);
            $tenants = $this->selectedTenants($settings->tenancyMode);
            $days = $this->integerOption('processed-days', $settings->retentionInboxProcessedDays);
            $chunk = $this->integerOption('chunk', 1000);
            $sleepMs = $this->integerOption('sleep-ms', 50);
            $maxRuntime = $this->integerOption('max-runtime', 300);

            if ($days < 1 || $chunk < 1 || $maxRuntime < 1) {
                throw new \InvalidArgumentException('Invalid option: --processed-days, --chunk and --max-runtime must be at least 1.');
            }

            $scopes = $this->laravel->make(DatabaseScopes::class);
            $pruner = $this->laravel->make(InboxPruner::class);
            $clock = $this->laravel->make(Clock::class);
        } catch (InvalidConfiguration|\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $total = 0;
        $stoppedEarly = false;

        try {
            $deadline = $clock->monotonicNanos() + $maxRuntime * 1_000_000_000;
            $failed = $scopes->each($tenants, static function (TenantContext $scope, ?array $rows) use ($pruner, $days, $chunk, $sleepMs, $dryRun, $deadline, &$total, &$stoppedEarly): void {
                /** @var list<string>|null $rows */
                [$deleted, $early] = $pruner->prune($scope, $days, $chunk, $sleepMs, $dryRun, $rows, $deadline);
                $total += $deleted;
                $stoppedEarly = $stoppedEarly || $early;
            });
        } catch (UnsupportedDatabase $e) {
            $this->components->error($e->getMessage());

            return 3;
        } catch (\Throwable $e) {
            report($e);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info($dryRun
            ? "Dry run: {$total} messages would be deleted. Nothing was changed."
            : "Deleted {$total} messages and their attempts.");
        // Every run: this window is also what recognizes a sender's retry.
        $this->components->warn("After pruning, a message the sender sends again with the same key is accepted and processed again. Keep --processed-days ({$days}) above the longest time a sender keeps retrying.");

        if ($stoppedEarly) {
            $this->components->warn("Stopped at the time limit ({$maxRuntime} s) with more to delete. Run it again to continue.");
        }

        foreach ($failed as $tenant => $error) {
            $this->components->error("Tenant {$tenant} could not be pruned: {$error}");
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
