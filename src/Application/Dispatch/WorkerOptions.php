<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;

/** The options of one worker run (docs/api/artisan-commands.md, "outbox:work"). */
final readonly class WorkerOptions
{
    /**
     * @param  int  $maxJobs  stop after this many deliveries; 0 means no limit
     * @param  int  $maxTimeSeconds  stop after this long, between batches; 0 means no limit
     * @param  int  $recoveryIntervalSeconds  0 turns inline recovery off
     * @param  list<string>  $tenants  serve only these; empty means all
     * @param  list<string>  $excludeTenants
     * @param  int  $dbRetryLimit  reconnect attempts before giving up; 0 means keep trying
     * @param  list<string>  $sources  inbox only: serve only these sources; empty means all
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public int $batch = 10,
        public int $sleepMinMs = 250,
        public int $sleepMaxMs = 5000,
        public int $maxJobs = 0,
        public int $maxTimeSeconds = 0,
        public int $memoryMb = 128,
        public bool $once = false,
        public bool $stopWhenEmpty = false,
        public int $recoveryIntervalSeconds = 30,
        public ?string $name = null,
        public array $tenants = [],
        public array $excludeTenants = [],
        public int $shard = 0,
        public int $shardCount = 1,
        public int $dbRetryLimit = 0,
        public array $sources = [],
    ) {
        self::require($batch >= 1 && $batch <= ClaimRequest::MAX_BATCH, 'batch must be between 1 and '.ClaimRequest::MAX_BATCH);
        self::require($sleepMinMs >= 1, 'sleep-min must be at least 1 millisecond');
        self::require($sleepMaxMs >= $sleepMinMs, 'sleep-max must not be smaller than sleep-min');
        self::require($maxJobs >= 0, 'max-jobs must not be negative');
        self::require($maxTimeSeconds >= 0, 'max-time must not be negative');
        self::require($memoryMb >= 1, 'memory must be at least 1 MB');
        self::require($recoveryIntervalSeconds >= 0, 'recovery-interval must not be negative');
        self::require($dbRetryLimit >= 0, 'db-retry-limit must not be negative');
        self::require($name === null || preg_match('/\A[A-Za-z0-9._-]{1,40}\z/', $name) === 1, 'name must be 1 to 40 characters from A-Z a-z 0-9 . _ -');
        self::require($shardCount >= 1 && $shard >= 0 && $shard < $shardCount, 'tenant-shard K/N needs 0 <= K < N');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    private static function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new \InvalidArgumentException('Invalid option: '.$message.'.');
        }
    }
}
