<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Http;

use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxIngestor;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The HTTP edge of the inbox. It turns the request into a framework-free
 * InboundRequest and the answer into a response; every decision is the ingestor's.
 */
final class InboxController
{
    public function __construct(private readonly InboxIngestor $ingestor) {}

    public function __invoke(Request $request): JsonResponse
    {
        $parameters = [];

        foreach ($request->route()?->parameters() ?? [] as $name => $value) {
            if (is_string($value)) {
                $parameters[(string) $name] = $value;
            }
        }

        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = implode(', ', array_map(strval(...), $values));
        }

        $response = $this->ingestor->receive(
            $parameters['source'] ?? '',
            new InboundRequest($request->getHost(), '/'.ltrim($request->getPathInfo(), '/'), $parameters, $headers, $request->getContent()),
        );

        return new JsonResponse($response->body, $response->status, $response->headers + ['Cache-Control' => 'no-store']);
    }
}
