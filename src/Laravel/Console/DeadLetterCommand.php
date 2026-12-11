<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Endpoints\EndpointManager;
use Gajendrarahul\ReliableMessaging\Application\Operations\DatabaseScopes;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Illuminate\Console\Command;

/**
 * What replaying and discarding share: choosing dead letters, showing how many,
 * asking, and doing it. Exit codes: 0 done, 1 database error, 2 bad options, 3
 * unsupported database.
 *
 * @internal
 */
abstract class DeadLetterCommand extends Command
{
    use SelectsTenants;

    protected const SHARED_OPTIONS = '
        {ids?* : Delivery ids. Leave them out to select with the options}
        {--endpoint= : Only this endpoint, by id or name}
        {--event-type= : Only this event type}
        {--failure-class= : transient, permanent, security or configuration}
        {--failure-code= : For example http_503}
        {--since= : Dead-lettered at or after this time}
        {--until= : Dead-lettered before this time}
        {--limit=100 : The most deliveries, oldest first (up to 10000)}
        {--reason= : Why, for the audit log. Required}
        {--actor= : Who is running this, for the audit log}
        {--dry-run : Show what would change, and change nothing}
        {--force : Do not ask for confirmation}
        {--tenant=* : Only these tenants}
        {--all-tenants : Every tenant}';

    private const SHOWN_IDS = 20;

    private const FILTERS = ['endpoint', 'event-type', 'failure-class', 'failure-code', 'since', 'until'];

    /** "replay" or "discard". */
    abstract protected function verb(): string;

    /**
     * Reads the command's own options and returns what to do with a selection.
     *
     * @return \Closure(DeadLetterManager, TenantContext, list<DeliveryId>|DeadLetterFilter, string, string, int): array{int, int} how many changed, and how many did not
     */
    abstract protected function action(): \Closure;

    public function handle(): int
    {
        try {
            $settings = $this->laravel->make(Settings::class);
            $mode = $settings->tenancyMode;
            $tenants = $this->selectedTenants($mode);
            $reason = $this->textOption('reason')
                ?? throw new \InvalidArgumentException('Invalid option: --reason is required.');
            $actor = $this->textOption('actor') ?? 'cli:'.get_current_user();

            if (mb_strlen($actor) > 191 || mb_strlen($reason) > 1000) {
                throw new \InvalidArgumentException('Invalid option: --actor takes at most 191 characters and --reason 1000.');
            }

            $limit = $this->integerOption('limit', 100);

            if ($limit < 1 || $limit > DeadLetterManager::MAX_LIMIT) {
                throw new \InvalidArgumentException('Invalid option: --limit must be between 1 and '.DeadLetterManager::MAX_LIMIT.'.');
            }

            $ids = $this->ids($mode, $tenants, $limit);
            $selectionFor = $ids === [] ? $this->filterOptions() : static fn (TenantContext $tenant): array => $ids;
            $act = $this->action();
            $scopes = $this->laravel->make(DatabaseScopes::class);
            $manager = $this->laravel->make(DeadLetterManager::class);
            $deliveries = $this->laravel->make(DeliveryRepository::class);
        } catch (InvalidConfiguration|\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        try {
            // Look first, so the operator sees how much is about to change.
            /** @var list<array{TenantContext, list<DeliveryId>|DeadLetterFilter, list<DeliveryId>}> $found */
            $found = [];
            $remaining = $limit;
            $failed = $scopes->each($tenants, function (TenantContext $scope, ?array $rows) use ($mode, $deliveries, $manager, $selectionFor, &$found, &$remaining): void {
                $here = $rows ?? ($mode === TenancyMode::Shared ? $deliveries->tenantsWithDeadLetters($scope) : [$scope->tenantId]);

                foreach ($here as $tenantId) {
                    if (! is_string($tenantId) || $remaining < 1) {
                        continue;
                    }

                    $tenant = new TenantContext($tenantId, $scope->connectionName);
                    $selection = $selectionFor($tenant);

                    if ($selection === null) {
                        continue;
                    }

                    $selected = $manager->select($tenant, $selection, $remaining);

                    if ($selected !== []) {
                        $found[] = [$tenant, $selection, $selected];
                        $remaining -= count($selected);
                    }
                }
            });
            $all = array_merge([], ...array_map(static fn (array $entry): array => $entry[2], $found));

            if ($all === []) {
                $this->components->info('No dead letters match.');

                return $this->finish($failed);
            }

            $this->show($all);

            if ($this->option('dry-run')) {
                $this->components->info('Dry run: nothing was changed.');

                return $this->finish($failed);
            }

            if (! $this->option('force') && $this->input->isInteractive()
                && ! $this->components->confirm(ucfirst($this->verb()).' them?', false)
            ) {
                $this->components->info('Nothing was changed.');

                return $this->finish($failed);
            }

            $changed = 0;
            $skipped = 0;
            $affected = array_values(array_unique(array_map(static fn (array $entry): string => $entry[0]->tenantId, $found)));
            $failed += $scopes->each($mode === TenancyMode::Single ? $tenants : $affected, function (TenantContext $scope) use ($mode, $manager, $found, $act, $actor, $reason, &$changed, &$skipped): void {
                foreach ($found as [$tenant, $selection, $selected]) {
                    if ($mode === TenancyMode::Separate && $tenant->tenantId !== $scope->tenantId) {
                        continue;
                    }

                    // No more than what was shown, even if others have since arrived.
                    [$done, $left] = $act($manager, $tenant, $selection, $actor, $reason, count($selected));
                    $changed += $done;
                    $skipped += $left;
                }
            });
        } catch (UnsupportedDatabase $e) {
            $this->components->error($e->getMessage());

            return 3;
        } catch (\Throwable $e) {
            report($e);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("{$changed} {$this->verb()}ed, {$skipped} skipped.");

        return $this->finish($failed);
    }

    /**
     * @param  list<string>|null  $tenants
     * @return list<DeliveryId>
     */
    private function ids(TenancyMode $mode, ?array $tenants, int $limit): array
    {
        $given = $this->argument('ids');
        $ids = [];

        foreach (is_array($given) ? $given : [] as $id) {
            $ids[] = new DeliveryId(is_string($id) ? $id : '');
        }

        if ($ids === []) {
            return [];
        }

        foreach (self::FILTERS as $filter) {
            if ($this->textOption($filter) !== null) {
                throw new \InvalidArgumentException("Invalid option: give delivery ids or --{$filter}, not both.");
            }
        }

        if ($mode !== TenancyMode::Single && ($tenants === null || count($tenants) !== 1)) {
            throw new \InvalidArgumentException('Invalid option: delivery ids need exactly one --tenant.');
        }

        if (count($ids) > $limit) {
            throw new \InvalidArgumentException("Invalid option: more ids than --limit ({$limit}).");
        }

        return $ids;
    }

    /**
     * @return \Closure(TenantContext): ?DeadLetterFilter the filter for one tenant, or null when the named endpoint is not theirs
     */
    private function filterOptions(): \Closure
    {
        $class = $this->textOption('failure-class');
        $failureClass = $class === null ? null : (FailureClass::tryFrom($class)
            ?? throw new \InvalidArgumentException('Invalid option: --failure-class must be transient, permanent, security or configuration.'));
        $endpoint = $this->textOption('endpoint');
        $eventType = $this->textOption('event-type');
        $failureCode = $this->textOption('failure-code');
        $since = $this->timeOption('since');
        $until = $this->timeOption('until');
        // Refuse a filter that makes no sense now, not after looking at the first tenant.
        $base = new DeadLetterFilter(null, $eventType, $failureClass, $failureCode, $since, $until);

        if ($endpoint === null) {
            return static fn (TenantContext $tenant): DeadLetterFilter => $base;
        }

        return function (TenantContext $tenant) use ($endpoint, $eventType, $failureClass, $failureCode, $since, $until): ?DeadLetterFilter {
            $id = $this->endpointId($tenant, $endpoint);

            return $id === null ? null : new DeadLetterFilter($id, $eventType, $failureClass, $failureCode, $since, $until);
        };
    }

    private function endpointId(TenantContext $tenant, string $idOrName): ?EndpointId
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $idOrName) === 1) {
            return new EndpointId($idOrName);
        }

        foreach ($this->laravel->make(EndpointManager::class)->list($tenant, true) as $endpoint) {
            if ($endpoint->name === $idOrName) {
                return $endpoint->id;
            }
        }

        return null;
    }

    private function timeOption(string $name): ?\DateTimeImmutable
    {
        $value = $this->textOption($name);

        if ($value === null) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw new \InvalidArgumentException("Invalid option: --{$name} is not a time. For example 2026-12-10 or \"2026-12-10 14:00\".");
        }
    }

    /**
     * @param  non-empty-list<DeliveryId>  $ids
     */
    private function show(array $ids): void
    {
        $count = count($ids);
        $this->components->info($count === 1 ? '1 delivery selected:' : "{$count} deliveries selected:");

        foreach (array_slice($ids, 0, self::SHOWN_IDS) as $id) {
            $this->line('  '.$id->value);
        }

        if ($count > self::SHOWN_IDS) {
            $this->line('  … and '.($count - self::SHOWN_IDS).' more');
        }
    }

    /**
     * @param  array<string, string>  $failed
     */
    private function finish(array $failed): int
    {
        foreach ($failed as $tenant => $error) {
            $this->components->error("Tenant {$tenant} could not be processed: {$error}");
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
