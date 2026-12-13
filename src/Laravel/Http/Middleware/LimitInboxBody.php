<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Http\Middleware;

use Closure;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxResponse;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns away a body over the limit before anything reads or stores it: first by the
 * declared length, then, for a body that did not declare one, by reading at most one
 * byte more than the limit.
 */
final class LimitInboxBody
{
    public function __construct(private readonly Settings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $limit = $this->settings->inboxMaxBodyBytes;
        $declared = $request->headers->get('Content-Length');

        if ($declared !== null && ctype_digit($declared) && (int) $declared > $limit) {
            return $this->tooLarge();
        }

        // A sender may send more than it says, or use chunked encoding.
        $stream = $request->getContent(true);
        $head = stream_get_contents($stream, $limit + 1);

        if ($head !== false && strlen($head) > $limit) {
            return $this->tooLarge();
        }

        rewind($stream);

        return $next($request);
    }

    private function tooLarge(): JsonResponse
    {
        $response = InboxResponse::payloadTooLarge();

        return new JsonResponse($response->body, $response->status, ['Cache-Control' => 'no-store', 'Connection' => 'close']);
    }
}
