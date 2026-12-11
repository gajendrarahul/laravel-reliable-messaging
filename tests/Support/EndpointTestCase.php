<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Application\Endpoints\EndpointManager;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\CreatedEndpoint;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Illuminate\Database\Connection;

/** A recording database where endpoints can be created through the public API. */
abstract class EndpointTestCase extends RecordingTestCase
{
    protected function recordingDatabase(string $server): Connection
    {
        // Endpoint secrets are encrypted with the application key.
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        return parent::recordingDatabase($server);
    }

    protected function endpoints(): EndpointManager
    {
        return $this->application()->make(EndpointManager::class);
    }

    protected function tenant(string $id = 'default'): TenantContext
    {
        return new TenantContext($id, 'lrm');
    }

    /**
     * @param  list<string>  $eventTypes
     */
    protected function createEndpoint(string $name = 'erp', array $eventTypes = ['*'], string $tenant = 'default'): CreatedEndpoint
    {
        return $this->endpoints()->create(
            $this->tenant($tenant),
            new EndpointDefinition($name, 'https://example.test/hook', $eventTypes),
            'user:1',
        );
    }
}
