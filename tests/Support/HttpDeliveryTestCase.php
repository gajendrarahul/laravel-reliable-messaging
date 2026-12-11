<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Infrastructure\Http\HttpTransportDriver;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\LoopbackGuard;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\Receiver;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\TestCertificates;
use Illuminate\Database\Connection;

/** A migrated database and the real HTTP transport, sending to a local receiver over TLS. */
abstract class HttpDeliveryTestCase extends DispatchTestCase
{
    /** @var list<Receiver> */
    private array $receivers = [];

    protected function tearDown(): void
    {
        foreach ($this->receivers as $receiver) {
            $receiver->stop();
        }

        $this->receivers = [];
        parent::tearDown();
    }

    protected function httpDatabase(string $server): Connection
    {
        $db = $this->dispatchDatabase($server);
        $this->useHttpTransport(TestCertificates::get()->authority);
        $this->application()->instance(DestinationGuard::class, new LoopbackGuard);

        return $db;
    }

    protected function useHttpTransport(?string $caBundle): void
    {
        $this->application()->instance(TransportDriver::class, new HttpTransportDriver(caBundle: $caBundle));
    }

    protected function receiver(?string $certificate = null, string $address = '127.0.0.1'): Receiver
    {
        return $this->receivers[] = Receiver::start($certificate ?? TestCertificates::get()->server, $address);
    }

    protected function plainReceiver(): Receiver
    {
        return $this->receivers[] = Receiver::start(null);
    }

    /**
     * Makes one delivery to the URL and sends it once.
     *
     * @param  array<string, mixed>  $endpoint  columns of the endpoint
     * @param  array<string, mixed>  $delivery  columns of the delivery
     * @return string the delivery id
     */
    protected function sendTo(Connection $db, string $url, array $endpoint = [], array $delivery = []): string
    {
        $endpointId = $this->insertEndpoint($db, ['url' => $url] + $endpoint);
        [$id] = $this->pending($db, 1, $delivery, $endpointId);
        $this->deliver($this->claimOne());

        return $id;
    }

    /**
     * @return array{mixed, mixed, mixed} status, failure class and failure code of a delivery
     */
    protected function outcome(Connection $db, string $delivery): array
    {
        $row = $this->delivery($db, $delivery);

        return [$row['status'], $row['last_failure_class'], $row['last_failure_code']];
    }
}
