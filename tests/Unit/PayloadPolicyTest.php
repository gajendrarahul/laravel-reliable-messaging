<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Message\PayloadPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\PayloadTooLarge;
use PHPUnit\Framework\TestCase;

final class PayloadPolicyTest extends TestCase
{
    public function test_a_payload_under_or_exactly_at_the_limit_is_accepted(): void
    {
        $policy = new PayloadPolicy(10);

        $policy->assertWithinLimit(str_repeat('a', 9));
        $policy->assertWithinLimit(str_repeat('a', 10));

        $this->expectNotToPerformAssertions();
    }

    public function test_one_byte_over_the_limit_is_rejected_with_both_sizes(): void
    {
        try {
            (new PayloadPolicy(10))->assertWithinLimit(str_repeat('a', 11));
            self::fail('Expected PayloadTooLarge.');
        } catch (PayloadTooLarge $e) {
            self::assertSame(11, $e->bytes);
            self::assertSame(10, $e->maxBytes);
        }
    }

    public function test_the_limit_counts_bytes_not_characters(): void
    {
        $this->expectException(PayloadTooLarge::class);

        (new PayloadPolicy(10))->assertWithinLimit(str_repeat('é', 6));
    }
}
