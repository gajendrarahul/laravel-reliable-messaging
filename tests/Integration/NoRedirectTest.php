<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A redirect could point anywhere, including inside our own network. */
final class NoRedirectTest extends HttpDeliveryTestCase
{
    #[DataProvider('engines')]
    public function test_no_redirect_status_is_followed(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        $elsewhere = $this->receiver();

        foreach ([301, 302, 303, 307, 308] as $status) {
            $id = $this->sendTo($db, $receiver->url("/redirect?status={$status}&to=".rawurlencode($elsewhere->url('/landed'))));

            self::assertSame(['dead_lettered', 'configuration', 'redirect_not_followed'], $this->outcome($db, $id), (string) $status);
        }

        self::assertCount(5, $receiver->requests());
        self::assertSame([], $elsewhere->requests());
    }
}
