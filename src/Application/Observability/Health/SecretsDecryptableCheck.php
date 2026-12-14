<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthThresholds;

/** Decrypts a few random endpoint secrets: a changed application key shows up here before it shows up as failed deliveries. */
final class SecretsDecryptableCheck implements HealthCheck
{
    public const SAMPLE = 5;

    public function __construct(
        private readonly HealthProbe $probe,
        private readonly SecretCipher $cipher,
        private readonly HealthThresholds $thresholds,
    ) {}

    public function id(): string
    {
        return 'secrets.decryptable';
    }

    public function run(HealthTarget $target): CheckResult
    {
        $secrets = $this->probe->sampleSecrets($target->scope, $target->tenants, self::SAMPLE, $this->thresholds->tenantTimeoutSeconds);
        $failed = 0;

        foreach ($secrets as $encrypted) {
            try {
                $this->cipher->decrypt($encrypted);
            } catch (\Throwable) {
                $failed++;
            }
        }

        if ($failed > 0) {
            // Which endpoints, and the secrets themselves, are not reported.
            return new CheckResult($this->id(), HealthStatus::Critical, $failed, 0, 'endpoints', "{$failed} of ".count($secrets).' sampled endpoint secrets cannot be decrypted: was the application key changed?');
        }

        return CheckResult::ok($this->id(), count($secrets).' sampled');
    }
}
