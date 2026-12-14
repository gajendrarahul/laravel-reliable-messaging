<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Http\Middleware;

use Closure;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContext;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContextStack;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives a request a correlation id, so every message recorded while it is handled
 * carries it (docs/observability/logging.md). The id comes from X-Correlation-Id only
 * when `observability.trust_incoming_correlation` is on and the value is plain text of
 * a sensible length; otherwise a UUIDv7 is made. It is sent back in the response.
 */
final class CorrelationMiddleware
{
    public const HEADER = 'X-Correlation-Id';

    public function __construct(
        private readonly Settings $settings,
        private readonly MessageContextStack $contexts,
        private readonly IdGenerator $ids,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $id = $this->incoming($request) ?? $this->ids->uuid7();
        $request->attributes->set('reliable-messaging.correlation_id', $id);

        // The stack pops the context in `finally`: a request never leaves one behind for the next.
        $response = $this->contexts->run(new MessageContext($id), static fn (): mixed => $next($request));

        if (! $response instanceof Response) {
            throw new \LogicException('A middleware must return a response.');
        }

        $response->headers->set(self::HEADER, $id);

        return $response;
    }

    private function incoming(Request $request): ?string
    {
        if (! $this->settings->observability->trustIncomingCorrelation) {
            return null;
        }

        $value = $request->headers->get(self::HEADER);

        if ($value === null || strlen($value) > MessageContext::MAX_ID_LENGTH || preg_match('/\A[A-Za-z0-9._:\-]+\z/', $value) !== 1) {
            return null;
        }

        return $value;
    }
}
