<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Testing\InboxRequestFactory;
use Gajendrarahul\ReliableMessaging\Testing\SignedInboxRequest;
use Illuminate\Database\Connection;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives webhooks over HTTP. The route exists only if sources are configured when the
 * application boots, so they are set here and the database is chosen by each test.
 */
abstract class InboxHttpTestCase extends InboxTestCase
{
    protected const SECRET = 'whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    /**
     * Inbox settings that differ from the package's defaults.
     *
     * @return array<string, mixed>
     */
    protected function inboxSettings(): array
    {
        $standard = ['verifier' => 'standard_webhooks_v1', 'secrets' => [self::SECRET]];

        return [
            'sources' => [
                'stripe' => $standard + [
                    'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id'],
                    'event_type' => ['from' => 'payload_path', 'path' => 'type'],
                ],
                'bypath' => $standard + ['idempotency' => ['strategy' => 'payload_path', 'path' => 'id']],
                'nokey' => $standard + ['idempotency' => ['strategy' => 'header', 'header' => 'x-request-key']],
                'fixed' => $standard + ['idempotency' => ['strategy' => 'header', 'header' => 'webhook-id'], 'tenant' => 'fixed:acme'],
            ],
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $defaults = require ReliableMessagingServiceProvider::configPath();
        $inbox = $this->inboxSettings() + $defaults['inbox'];
        $inbox['route'] = ($this->routeSettings()) + $inbox['route'];
        config()->set('reliable-messaging.inbox', $inbox);
    }

    /**
     * @return array<string, mixed>
     */
    protected function routeSettings(): array
    {
        return [];
    }

    protected function httpDatabase(string $server): Connection
    {
        $this->events = new RecordingEventPublisher;
        $this->application()->instance(EventPublisher::class, $this->events);

        return $this->inboxDatabase($server);
    }

    protected function signer(): InboxRequestFactory
    {
        return InboxRequestFactory::standardWebhooks(self::SECRET);
    }

    /**
     * @return TestResponse<Response>
     */
    protected function send(SignedInboxRequest $request, string $uri = '/webhooks/stripe'): TestResponse
    {
        $server = [];

        foreach ($request->headers as $name => $value) {
            $server[$name === 'content-type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', $uri, [], [], [], $server, $request->body);
    }
}
