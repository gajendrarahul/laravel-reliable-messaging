<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryCounts;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRunner;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Illuminate\Console\Command;

/**
 * Safe to schedule every minute, and to run while workers are running. Exit
 * codes: 0 done, 1 database error, 2 bad options, 3 unsupported database.
 */
final class RecoverExpiredCommand extends Command
{
    use ReadsOptions;

    protected $signature = 'outbox:recover-expired
        {--target=all : outbox or all}
        {--limit=1000 : The most expired leases handled per database}
        {--tenant=* : Only these tenants}
        {--all-tenants : Every tenant}
        {--actor= : Who is running this, for the audit log}
        {--dry-run : Show what would change, and change nothing}
        {--json : Machine-readable output}';

    protected $description = 'Take back deliveries whose worker did not finish in time';

    public function handle(): int
    {
        try {
            $settings = $this->laravel->make(Settings::class);
            $request = $this->request($settings);
            $runner = $this->laravel->make(RecoveryRunner::class);
        } catch (InvalidConfiguration|\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        try {
            [$counts, $failed] = $runner->run($request);
        } catch (UnsupportedDatabase $e) {
            $this->components->error($e->getMessage());

            return 3;
        } catch (\Throwable $e) {
            report($e);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->print($counts, $failed, $request->dryRun);

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    private function request(Settings $settings): RecoveryRequest
    {
        $target = $this->textOption('target') ?? 'all';

        if (! in_array($target, ['outbox', 'all'], true)) {
            throw new \InvalidArgumentException('Invalid option: --target must be "outbox" or "all". The inbox is not part of this version yet.');
        }

        $tenants = $this->listOption('tenant');
        $all = (bool) $this->option('all-tenants');

        if ($tenants !== [] && $all) {
            throw new \InvalidArgumentException('Invalid option: use --tenant or --all-tenants, not both.');
        }

        // Nobody should touch every tenant by leaving an option out.
        if ($settings->tenancyMode !== TenancyMode::Single && $tenants === [] && ! $all) {
            throw new \InvalidArgumentException("Invalid option: tenancy mode \"{$settings->tenancyMode->value}\" needs --tenant or --all-tenants.");
        }

        $actor = $this->textOption('actor') ?? 'cli:'.get_current_user();

        if (mb_strlen($actor) > 191) {
            throw new \InvalidArgumentException('Invalid option: --actor must be at most 191 characters.');
        }

        $limit = $this->integerOption('limit', 1000);

        if ($limit < 1) {
            throw new \InvalidArgumentException('Invalid option: --limit must be at least 1.');
        }

        return new RecoveryRequest(
            limit: $limit,
            tenants: $tenants === [] ? null : $tenants,
            actor: $actor,
            dryRun: (bool) $this->option('dry-run'),
        );
    }

    /**
     * @param  array<string, string>  $failed
     */
    private function print(RecoveryCounts $counts, array $failed, bool $dryRun): void
    {
        if ($this->option('json')) {
            $this->line(json_encode([
                'dry_run' => $dryRun,
                'tenants' => (object) $counts->byTenant(),
                'failed' => (object) $failed,
            ], JSON_THROW_ON_ERROR));

            return;
        }

        if ($dryRun) {
            $this->components->info('Dry run: nothing was changed.');
        }

        if ($counts->isEmpty()) {
            $this->components->info('No expired leases and no unsettled messages.');
        } else {
            $rows = [];

            foreach ($counts->byTenant() as $tenant => $row) {
                $rows[] = [$tenant, 'outbox', $row['released'], $row['retried'], $row['dead'], $row['settled']];
            }

            $this->table(['Tenant', 'Target', 'Released', 'Retrying', 'Dead-lettered', 'Settled'], $rows);
        }

        foreach ($failed as $tenant => $error) {
            $this->components->error("Tenant {$tenant} could not be recovered: {$error}");
        }
    }
}
