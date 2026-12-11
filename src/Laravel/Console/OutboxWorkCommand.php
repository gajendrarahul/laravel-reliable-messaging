<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\OutboxWorker;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Illuminate\Console\Command;
use Psr\Log\LoggerInterface;

/**
 * Exit codes: 0 graceful stop, 1 runtime failure, 2 bad options or
 * configuration, 3 unsupported or unsafe database.
 */
final class OutboxWorkCommand extends Command
{
    use ReadsOptions;

    protected $signature = 'outbox:work
        {--batch= : Deliveries claimed at a time, 1 to 500}
        {--sleep-min= : Shortest idle sleep in milliseconds}
        {--sleep-max= : Longest idle sleep in milliseconds}
        {--max-jobs= : Stop after this many deliveries (0 = no limit)}
        {--max-time= : Stop after this many seconds (0 = no limit)}
        {--memory= : Stop above this many megabytes}
        {--once : Handle one batch, then stop}
        {--stop-when-empty : Stop when there is nothing to do}
        {--recovery-interval= : Seconds between lease recoveries (0 = off)}
        {--name= : A label added to the worker id}
        {--tenant=* : Serve only these tenants}
        {--all-tenants : Serve every tenant (the default)}
        {--exclude-tenant=* : Do not serve these tenants}
        {--tenant-shard= : Serve one share of the tenants, as K/N (separate mode)}
        {--db-retry-limit= : Reconnect attempts before giving up (0 = keep trying)}';

    protected $description = 'Deliver outbox messages until stopped';

    public function handle(): int
    {
        try {
            $settings = $this->laravel->make(Settings::class);
            $options = $this->workerOptions($settings);

            if (! $this->laravel->bound(TransportDriver::class)) {
                $this->components->error('No transport is available, so nothing can be sent. HTTP delivery is not part of this version yet.');

                return self::INVALID;
            }

            $worker = $this->laravel->make(OutboxWorker::class);
        } catch (InvalidConfiguration|\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        $stop = new StopSignal;

        if (! $stop->listen()) {
            $this->components->warn('The pcntl extension is missing, so a signal stops the worker abruptly. Use --max-time to restart cleanly.');
        }

        try {
            $summary = $worker->run(
                $options,
                $stop,
                function (string $workerId, ?string $server) use ($settings, $options): void {
                    // With a database per tenant there is no single server to name.
                    $unknown = $settings->tenancyMode === TenancyMode::Separate ? 'one database per tenant' : 'database not reachable yet';

                    $this->components->info(sprintf(
                        'Worker %s: %s, %s tenancy, batch %d.',
                        $workerId,
                        $server ?? $unknown,
                        $settings->tenancyMode->value,
                        $options->batch,
                    ));
                },
                $this->output->isVerbose() ? $this->printDelivery(...) : null,
            );
        } catch (UnsupportedDatabase $e) {
            $this->laravel->make(LoggerInterface::class)->critical('messaging.worker.capability_refused', ['reason' => $e->getMessage()]);
            $this->components->error($e->getMessage());

            return 3;
        } catch (\Throwable $e) {
            report($e);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $stop->restore();
        }

        $results = [];
        foreach ($summary->results as $result => $count) {
            $results[] = "{$count} {$result}";
        }

        $this->components->info(sprintf(
            'Stopped (%s) after %d deliveries%s.',
            $summary->reason,
            $summary->processed,
            $results === [] ? '' : ': '.implode(', ', $results),
        ));

        return $summary->failed() ? self::FAILURE : self::SUCCESS;
    }

    private function workerOptions(Settings $settings): WorkerOptions
    {
        [$shard, $shards] = $this->shard($settings);

        return new WorkerOptions(
            batch: $this->integerOption('batch', $settings->batchSize),
            sleepMinMs: $this->integerOption('sleep-min', $settings->pollMinSleepMs),
            sleepMaxMs: $this->integerOption('sleep-max', $settings->pollMaxSleepMs),
            maxJobs: $this->integerOption('max-jobs', 0),
            maxTimeSeconds: $this->integerOption('max-time', 0),
            memoryMb: $this->integerOption('memory', 128),
            once: (bool) $this->option('once'),
            stopWhenEmpty: (bool) $this->option('stop-when-empty'),
            recoveryIntervalSeconds: $this->integerOption('recovery-interval', $settings->recoveryIntervalSeconds),
            name: $this->textOption('name'),
            tenants: $this->listOption('tenant'),
            excludeTenants: $this->listOption('exclude-tenant'),
            shard: $shard,
            shardCount: $shards,
            dbRetryLimit: $this->integerOption('db-retry-limit', 0),
        );
    }

    /**
     * @return array{int, int} this worker's share and the number of shares
     */
    private function shard(Settings $settings): array
    {
        $value = $this->textOption('tenant-shard');

        if ($value === null) {
            return [0, 1];
        }

        if ($settings->tenancyMode !== TenancyMode::Separate) {
            throw new \InvalidArgumentException('Invalid option: --tenant-shard needs tenancy mode "separate".');
        }

        if (preg_match('/\A(\d{1,6})\/(\d{1,6})\z/', $value, $parts) !== 1) {
            throw new \InvalidArgumentException('Invalid option: --tenant-shard must look like 3/8.');
        }

        return [(int) $parts[1], (int) $parts[2]];
    }

    private function printDelivery(DeliveryReport $report): void
    {
        $this->line(sprintf(
            '%-9s d=%s e=%s a=%s %s %dms',
            $report->result->value,
            substr($report->delivery->id->value, -8),
            substr($report->delivery->endpointId->value, -8),
            $report->attempt ?? '-',
            $report->httpStatus ?? '-',
            $report->durationMs,
        ));
    }
}
