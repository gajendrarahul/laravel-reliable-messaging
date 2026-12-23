<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\BeginAttempt;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\BuildRequest;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\CircuitGate;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\Classify;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\Complete;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\EndpointGate;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\LoadDeliveryContext;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\ResolveDestination;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\Send;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\Sign;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\Stage;
use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionGuard;
use Gajendrarahul\ReliableMessaging\Contracts\WorkerDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;

/**
 * Takes one claimed delivery through a fixed series of stages. An error in LRM
 * itself is recorded as a failed attempt, so a delivery that always breaks is
 * eventually dead-lettered instead of looping (failure-handling.md, rule 5).
 */
final class DeliveryPipeline
{
    private const INTERNAL_ERROR = 'internal_error';

    /** @var list<Stage> in the order they run */
    private readonly array $stages;

    public function __construct(
        LoadDeliveryContext $load,
        EndpointGate $gate,
        CircuitGate $circuit,
        private readonly BeginAttempt $begin,
        BuildRequest $build,
        Sign $sign,
        ResolveDestination $resolve,
        Send $send,
        Classify $classify,
        Complete $complete,
        private readonly AttemptCompletion $completion,
        private readonly WorkerDatabase $database,
        private readonly TransactionGuard $guard,
        private readonly LoggerInterface $logger,
        private readonly MetricsRecorder $metrics,
    ) {
        $this->stages = [$load, $gate, $circuit, $begin, $build, $sign, $resolve, $send, $classify, $complete];
    }

    /**
     * @return list<class-string<Stage>>
     */
    public function stages(): array
    {
        return array_map(static fn (Stage $stage): string => $stage::class, $this->stages);
    }

    /**
     * @throws \Throwable only when the database connection is lost
     */
    public function process(TenantContext $tenant, LeasedDelivery $delivery, string $workerId): DeliveryReport
    {
        $state = new DeliveryState($tenant, $delivery, $workerId);

        foreach ($this->stages as $stage) {
            try {
                $report = $stage->handle($state);
                // Some stages publish events. The next one must not write inside a listener's transaction.
                $this->guard->closeLeaked($tenant, $stage::class);
            } catch (\Throwable $e) {
                // Whether the last write happened is unknown, so nothing more is
                // written. Lease recovery sorts it out.
                if ($this->database->lostConnection($e)) {
                    throw $e;
                }

                $this->log($state, $stage, $e);

                return $stage instanceof Complete
                    ? $state->report(DeliveryResult::Unrecorded, internalError: true)
                    : $this->recordInternalError($state, $e);
            }

            if ($report !== null) {
                return $report;
            }
        }

        throw new \LogicException('The last stage must produce a report.');
    }

    private function recordInternalError(DeliveryState $state, \Throwable $error): DeliveryReport
    {
        try {
            if ($state->attempt === null && $this->begin->handle($state) !== null) {
                return $state->report(DeliveryResult::Skipped, internalError: true);
            }

            // The class only: a message could carry payload or secret contents.
            $result = $this->completion->failed($state, FailureClass::Transient, self::INTERNAL_ERROR, $error::class);

            return $state->report($result, internalError: true);
        } catch (\Throwable $e) {
            if ($this->database->lostConnection($e)) {
                throw $e;
            }

            $this->log($state, null, $e);

            return $state->report(DeliveryResult::Unrecorded, internalError: true);
        }
    }

    private function log(DeliveryState $state, ?Stage $stage, \Throwable $e): void
    {
        $context = [
            'tenant_id' => $state->tenant->tenantId,
            'message_id' => $state->delivery->messageId->value,
            'delivery_id' => $state->delivery->id->value,
            'endpoint_id' => $state->delivery->endpointId->value,
            'worker_id' => $state->workerId,
            'stage' => $stage === null ? 'record_internal_error' : substr((string) strrchr($stage::class, '\\'), 1),
            'exception' => $e::class,
        ];

        $this->metrics->increment(MetricCatalog::INTERNAL_ERRORS, ['direction' => 'outbound', 'stage' => $context['stage']]);
        $this->logger->error('messaging.internal_error', $context);
        $this->logger->debug('messaging.internal_error.trace', $context + ['trace' => $e->getTraceAsString()]);
    }
}
