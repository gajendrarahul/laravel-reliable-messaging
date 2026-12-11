<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\Operations\DatabaseScopes;
use Gajendrarahul\ReliableMessaging\Application\Retention\Pruner;
use Gajendrarahul\ReliableMessaging\Application\Retention\PruneRequest;
use Gajendrarahul\ReliableMessaging\Domain\Retention\PruneCounts;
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
final class PruneCommand extends Command
{
    use SelectsTenants;

    protected $signature = 'outbox:prune
        {--delivered-days= : Delete messages that finished more than this many days ago (default retention.delivered_days)}
        {--include-dead-letters : Also delete old dead-lettered messages}
        {--dead-letter-days= : How old those must be. Required with --include-dead-letters}
        {--chunk=1000 : Messages deleted per transaction}
        {--sleep-ms=50 : Pause between transactions}
        {--max-runtime=300 : Stop after this many seconds}
        {--dry-run : Count what would be deleted, and delete nothing}
        {--tenant=* : Only these tenants}
        {--all-tenants : Every tenant}';

    protected $description = 'Delete old finished messages and their history';

    public function handle(): int
    {
        try {
            $settings = $this->laravel->make(Settings::class);
            $tenants = $this->selectedTenants($settings->tenancyMode);
            $request = $this->request($settings);
            $maxRuntime = $this->integerOption('max-runtime', 300);

            if ($maxRuntime < 1) {
                throw new \InvalidArgumentException('Invalid option: --max-runtime must be at least 1.');
            }

            $scopes = $this->laravel->make(DatabaseScopes::class);
            $pruner = $this->laravel->make(Pruner::class);
            $clock = $this->laravel->make(Clock::class);
        } catch (InvalidConfiguration|\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        $total = new PruneCounts;
        $stoppedEarly = false;

        try {
            // One time limit for the whole run, however many databases there are.
            $deadline = $clock->monotonicNanos() + $maxRuntime * 1_000_000_000;
            $failed = $scopes->each($tenants, static function (TenantContext $scope, ?array $rows) use ($pruner, $request, $deadline, &$total, &$stoppedEarly): void {
                /** @var list<string>|null $rows */
                $report = $pruner->prune($scope, $request, $rows, $deadline);
                $total = $total->plus($report->counts);
                $stoppedEarly = $stoppedEarly || $report->stoppedEarly;
            });
        } catch (UnsupportedDatabase $e) {
            $this->components->error($e->getMessage());

            return 3;
        } catch (\Throwable $e) {
            report($e);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info($request->dryRun
            ? "Dry run: {$total->messages} messages would be deleted. Nothing was changed."
            : "Deleted {$total->messages} messages, {$total->deliveries} deliveries and {$total->attempts} attempts.");

        if ($stoppedEarly) {
            $this->components->warn("Stopped at the time limit ({$maxRuntime} s) with more to delete. Run it again to continue.");
        }

        foreach ($failed as $tenant => $error) {
            $this->components->error("Tenant {$tenant} could not be pruned: {$error}");
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    private function request(Settings $settings): PruneRequest
    {
        $include = (bool) $this->option('include-dead-letters');
        $deadDays = $this->textOption('dead-letter-days') === null ? null : $this->integerOption('dead-letter-days', 0);

        // Dead letters are only ever deleted on purpose, with an age someone chose.
        if ($include && $deadDays === null) {
            throw new \InvalidArgumentException('Invalid option: --include-dead-letters needs --dead-letter-days.');
        }

        if (! $include && $deadDays !== null) {
            throw new \InvalidArgumentException('Invalid option: --dead-letter-days needs --include-dead-letters.');
        }

        return new PruneRequest(
            deliveredDays: $this->integerOption('delivered-days', $settings->retentionDeliveredDays),
            deadLetterDays: $deadDays,
            chunk: $this->integerOption('chunk', 1000),
            sleepMs: $this->integerOption('sleep-ms', 50),
            dryRun: (bool) $this->option('dry-run'),
        );
    }
}
