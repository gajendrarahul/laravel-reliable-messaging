<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\Observability\BacklogCollector;
use Gajendrarahul\ReliableMessaging\Application\Status\StatusReport;
use Gajendrarahul\ReliableMessaging\Application\Status\StatusReporter;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Status\StatusRequest;
use Gajendrarahul\ReliableMessaging\Domain\Status\TenantStatus;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Illuminate\Console\Command;

/**
 * A read-only snapshot of the backlog. Exit codes: 0 done, 1 database error,
 * 2 bad options, 3 unsupported database.
 */
final class OutboxStatusCommand extends Command
{
    use SelectsTenants;

    protected $signature = 'outbox:status
        {--tenant=* : Only these tenants}
        {--all-tenants : Every tenant}
        {--endpoint= : Limit deliveries and circuits to one endpoint, by id or name. Needs exactly one tenant}
        {--exact : Count finished rows exactly. Slow on a big MySQL table}
        {--metrics : Push the backlog gauges to the metrics recorder}
        {--json : Machine-readable output}';

    protected $description = 'Show the outbox backlog, dead letters and circuit breakers';

    public function handle(): int
    {
        try {
            $settings = $this->laravel->make(Settings::class);
            $tenants = $this->selectedTenants($settings->tenancyMode);
            $request = new StatusRequest($this->textOption('endpoint'), (bool) $this->option('exact'));

            // The gauges have no tenant or endpoint label: they are totals. A report of part of the
            // data would set them to the totals of that part, which a dashboard would take as the whole.
            if ($this->option('metrics') && ($tenants !== null || $request->endpoint !== null)) {
                throw new \InvalidArgumentException('--metrics sets totals, so it cannot be used with --endpoint, or with --tenant for a chosen part of the tenants. Use it with --all-tenants or on its own.');
            }

            $reporter = $this->laravel->make(StatusReporter::class);
        } catch (InvalidConfiguration|\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        try {
            $report = $reporter->report($tenants, $request);
        } catch (\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        } catch (UnsupportedDatabase $e) {
            $this->components->error($e->getMessage());

            return 3;
        } catch (\Throwable $e) {
            report($e);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('metrics')) {
            // For recorders that push (StatsD, a gateway): the gauges of this one run.
            $this->laravel->make(BacklogCollector::class)->publish($report->tenants);
        }

        $this->option('json') ? $this->json($report) : $this->text($report);

        return $report->failed === [] ? self::SUCCESS : self::FAILURE;
    }

    private function json(StatusReport $report): void
    {
        $this->line(json_encode([
            'tenants' => (object) array_map(static fn (TenantStatus $status): array => $status->toArray(), $report->tenants),
            'estimated_finished' => $report->estimatedFinished === null ? null : (object) $report->estimatedFinished,
            'failed' => (object) $report->failed,
        ], JSON_THROW_ON_ERROR));
    }

    private function text(StatusReport $report): void
    {
        if ($report->tenants === []) {
            $this->components->info('Nothing is stored yet.');
        }

        foreach ($report->tenants as $tenant => $status) {
            $this->components->twoColumnDetail("<options=bold>Tenant {$tenant}</>", '');
            $this->components->twoColumnDetail('Deliveries', $this->counts($status->deliveries));
            $this->components->twoColumnDetail('Oldest eligible pending', $this->age($status->oldestPendingAgeSeconds));
            $this->components->twoColumnDetail('In flight', "{$status->inFlight} ({$status->inFlightExpired} with an expired lease)");
            $this->components->twoColumnDetail('Dead letters', "{$status->deadLetters}, oldest ".$this->age($status->oldestDeadLetterAgeSeconds));
            $this->components->twoColumnDetail('Circuits', $this->counts($status->circuits).($status->unhealthyEndpoints === [] ? '' : ' ('.implode(', ', $status->unhealthyEndpoints).')'));
            $this->components->twoColumnDetail('Deferred', "{$status->deferred}, oldest ".$this->age($status->oldestDeferredAgeSeconds));

            if ($status->messages !== null) {
                $this->components->twoColumnDetail('Messages', $this->counts($status->messages));
            }

            if ($status->inbox !== null) {
                $this->components->twoColumnDetail('Inbox', $this->counts($status->inbox));
            }
        }

        if ($report->estimatedFinished !== null) {
            $figures = implode(', ', array_map(static fn (string $table, int $count): string => "{$table} ≥ {$count}", array_keys($report->estimatedFinished), $report->estimatedFinished));
            $this->components->warn("Finished rows are estimated for the whole database ({$figures}). Use --exact to count them.");
        }

        foreach ($report->failed as $tenant => $error) {
            $this->components->error("Tenant {$tenant} could not be read: {$error}");
        }
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function counts(array $counts): string
    {
        return implode(', ', array_map(static fn (string $name, int $count): string => "{$name} {$count}", array_keys($counts), $counts));
    }

    private function age(?int $seconds): string
    {
        return $seconds === null ? 'none' : "{$seconds} s";
    }
}
