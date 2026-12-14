<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\Observability\HealthChecker;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthProfile;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthReport;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthThresholds;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Illuminate\Console\Command;

/**
 * A monitoring probe, read-only. The exit code is the worst status found:
 * 0 OK, 1 WARNING, 2 CRITICAL, 3 UNKNOWN. Bad options also exit 3, because a
 * probe that cannot run has not found the system healthy.
 */
final class HealthCommand extends Command
{
    use SelectsTenants;

    protected $signature = 'messaging:health
        {--tenant=* : Only these tenants}
        {--all-tenants : Every tenant}
        {--profile=full : full, or inbox for the readiness of a web node}
        {--tenant-timeout=5 : Seconds one tenant may take before it is UNKNOWN}
        {--max-backlog-age=300 : Seconds the oldest due item may wait before WARNING (CRITICAL at twice)}
        {--max-dead-letters=0 : Dead letters allowed before WARNING}
        {--max-open-circuits=0 : Circuits that are not closed allowed before WARNING}
        {--recovery-interval=30 : How often recovery runs; leases expired for five times this are reported}
        {--json : Machine-readable output}';

    protected $description = 'Check the health of the outbox and inbox';

    public function handle(): int
    {
        try {
            $settings = $this->laravel->make(Settings::class);
            $tenants = $this->selectedTenants($settings->tenancyMode);
            $profile = HealthProfile::tryFrom($this->textOption('profile') ?? 'full')
                ?? throw new \InvalidArgumentException('Invalid option: --profile must be "full" or "inbox".');
            $thresholds = new HealthThresholds(
                $this->integerOption('max-backlog-age', 300),
                $this->integerOption('max-dead-letters', 0),
                $this->integerOption('max-open-circuits', 0),
                max(1, $this->integerOption('recovery-interval', 30)),
                max(1, $this->integerOption('tenant-timeout', 5)),
            );
            $checker = $this->laravel->make(HealthChecker::class);
        } catch (InvalidConfiguration|\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return HealthStatus::Unknown->exitCode();
        }

        try {
            $report = $checker->run($tenants, $profile, $thresholds);
        } catch (\Throwable $e) {
            // The checker answers for what it finds. This is a fault of its own.
            report($e);
            $this->components->error('The health check itself failed ('.$e::class.').');

            return HealthStatus::Unknown->exitCode();
        }

        $this->option('json') ? $this->line(json_encode($report->toArray(), JSON_THROW_ON_ERROR)) : $this->text($report);

        return $report->status()->exitCode();
    }

    private function text(HealthReport $report): void
    {
        $this->line("<options=bold>{$report->status()->value}</> at ".$report->checkedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s').' UTC');

        foreach ($report->tenants as $id => $tenant) {
            $this->newLine();
            $this->line("Tenant {$id}: {$tenant->status()->value}");

            foreach ($tenant->checks as $check) {
                $figure = $check->value === null ? '' : " {$check->value}".($check->unit === null ? '' : " {$check->unit}").($check->threshold === null ? '' : " (limit {$check->threshold})");
                $detail = $check->detail === null ? '' : " - {$check->detail}";
                $this->line(sprintf('  %-8s %s%s%s', $check->status->value, $check->id, $figure, $detail));
            }
        }
    }
}
