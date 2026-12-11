<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryPipeline;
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
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Testing\FakeTransport;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;

final class PipelineStageOrderTest extends TestCase
{
    /** The attempt is committed before anything leaves, and checks that cost nothing come first. */
    public function test_the_stages_run_in_a_fixed_order(): void
    {
        $this->application()->instance(TransportDriver::class, new FakeTransport);

        // Building the pipeline builds the secret cipher.
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        self::assertSame(
            [LoadDeliveryContext::class, EndpointGate::class, CircuitGate::class, BeginAttempt::class, BuildRequest::class, Sign::class, ResolveDestination::class, Send::class, Classify::class, Complete::class],
            $this->application()->make(DeliveryPipeline::class)->stages(),
        );
    }
}
