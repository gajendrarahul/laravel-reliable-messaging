<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxDeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Operations\DatabaseScopes;
use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Illuminate\Console\Command;

/**
 * What replaying and discarding inbox messages share: choosing dead letters, showing how
 * many, asking, and doing it. Exit codes: 0 done, 1 database error, 2 bad options, 3
 * unsupported database.
 *
 * @internal
 */
abstract class InboxDeadLetterCommand extends Command
{
    use SelectsTenants;

    protected const SHARED_OPTIONS = '
        {ids?* : Inbox message ids. Leave them out to select with the options}
        {--source= : Only this source}
        {--event-type= : Only this event type}
        {--failure-code= : For example processor_permanent}
        {--since= : Dead-lettered at or after this time}
        {--until= : Dead-lettered before this time}
        {--limit=100 : The most messages, oldest first (up to 10000)}
        {--reason= : Why, for the audit log. Required}
        {--actor= : Who is running this, for the audit log}
        {--dry-run : Show what would change, and change nothing}
        {--force : Do not ask for confirmation}
        {--tenant=* : Only these tenants}
        {--all-tenants : Every tenant}';

    private const SHOWN_IDS = 20;

    private const FILTERS = ['source', 'event-type', 'failure-code', 'since', 'until'];

    /** "replay" or "discard". */
    abstract protected function verb(): string;

    /**
     * Reads the command's own options and returns what to do with a selection.
     *
     * @return \Closure(InboxDeadLetterManager, TenantContext, list<string>|InboxDeadLetterFilter, string, string, int): int how many changed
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

            $selection = $this->selection($mode, $tenants, $limit, $settings);
            $act = $this->action();
            $scopes = $this->laravel->make(DatabaseScopes::class);
            $manager = $this->laravel->make(InboxDeadLetterManager::class);
            $inbox = $this->laravel->make(InboxRepository::class);
        } catch (InvalidConfiguration|\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        try {
            // Look first, so the operator sees how much is about to change.
            /** @var list<array{TenantContext, list<string>}> $found */
            $found = [];
            $remaining = $limit;
            $failed = $scopes->each($tenants, function (TenantContext $scope, ?array $rows) use ($mode, $inbox, $manager, $selection, &$found, &$remaining): void {
                $here = $rows ?? ($mode === TenancyMode::Shared ? $inbox->tenantsWithDeadLetters($scope) : [$scope->tenantId]);

                foreach ($here as $tenantId) {
                    if (! is_string($tenantId) || $remaining < 1) {
                        continue;
                    }

                    $tenant = new TenantContext($tenantId, $scope->connectionName);
                    $selected = $manager->select($tenant, $selection, $remaining);

                    if ($selected !== []) {
                        $found[] = [$tenant, $selected];
                        $remaining -= count($selected);
                    }
                }
            });
            $all = array_merge([], ...array_map(static fn (array $entry): array => $entry[1], $found));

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
            $affected = array_values(array_unique(array_map(static fn (array $entry): string => $entry[0]->tenantId, $found)));
            $failed += $scopes->each($mode === TenancyMode::Single ? $tenants : $affected, function (TenantContext $scope) use ($mode, $manager, $found, $act, $actor, $reason, &$changed): void {
                foreach ($found as [$tenant, $selected]) {
                    if ($mode === TenancyMode::Separate && $tenant->tenantId !== $scope->tenantId) {
                        continue;
                    }

                    // The messages that were shown, not whatever has arrived since.
                    $changed += $act($manager, $tenant, $selected, $actor, $reason, count($selected));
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

        $this->components->info("{$changed} {$this->verb()}ed.");

        return $this->finish($failed);
    }

    /**
     * Ids given on the command line, or the filter the options describe.
     *
     * @param  list<string>|null  $tenants
     * @return list<string>|InboxDeadLetterFilter
     */
    private function selection(TenancyMode $mode, ?array $tenants, int $limit, Settings $settings): array|InboxDeadLetterFilter
    {
        $given = $this->argument('ids');
        $ids = array_values(array_filter(is_array($given) ? $given : [], is_string(...)));

        if ($ids === []) {
            $source = $this->textOption('source');

            if ($source !== null && ! isset($settings->inboxSources[$source])) {
                throw new \InvalidArgumentException("Invalid option: --source \"{$source}\" is not a configured source.");
            }

            return new InboxDeadLetterFilter($source, $this->textOption('event-type'), $this->textOption('failure-code'), $this->timeOption('since'), $this->timeOption('until'));
        }

        foreach (self::FILTERS as $filter) {
            if ($this->textOption($filter) !== null) {
                throw new \InvalidArgumentException("Invalid option: give message ids or --{$filter}, not both.");
            }
        }

        if ($mode !== TenancyMode::Single && ($tenants === null || count($tenants) !== 1)) {
            throw new \InvalidArgumentException('Invalid option: message ids need exactly one --tenant.');
        }

        if (count($ids) > $limit) {
            throw new \InvalidArgumentException("Invalid option: more ids than --limit ({$limit}).");
        }

        return $ids;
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
     * @param  non-empty-list<string>  $ids
     */
    private function show(array $ids): void
    {
        $count = count($ids);
        $this->components->info($count === 1 ? '1 message selected:' : "{$count} messages selected:");

        foreach (array_slice($ids, 0, self::SHOWN_IDS) as $id) {
            $this->line('  '.$id);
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
