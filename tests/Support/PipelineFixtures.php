<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointView;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageRecord;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** Pipeline inputs for unit tests, without a database. */
final class PipelineFixtures
{
    public const MESSAGE = '0193b7c4-0000-7000-8000-000000000001';

    public const DELIVERY = '0193b7c4-0000-7000-8000-000000000002';

    public const ENDPOINT = '0193b7c4-0000-7000-8000-000000000003';

    public static function state(): DeliveryState
    {
        return new DeliveryState(
            new TenantContext('default', 'lrm'),
            new LeasedDelivery(
                new DeliveryId(self::DELIVERY),
                'default',
                new MessageId(self::MESSAGE),
                new EndpointId(self::ENDPOINT),
                new LeaseToken('0193b7c4-0000-4000-8000-000000000004'),
                'worker-a',
                0,
                12,
                false,
                1,
            ),
            'worker-a',
        );
    }

    public static function message(): MessageRecord
    {
        $when = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));

        return new MessageRecord(
            new MessageId(self::MESSAGE),
            'default',
            'app',
            'order.placed',
            1,
            'order',
            '42',
            null,
            '{"total":10}',
            str_repeat('a', 64),
            12,
            'correlation',
            null,
            null,
            MessageStatus::Pending,
            1,
            $when,
            $when,
            null,
        );
    }

    public static function endpoint(bool $enabled = true, bool $archived = false, ?int $timeout = null, ?int $connectTimeout = null): EndpointView
    {
        $when = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));

        return new EndpointView(
            new EndpointId(self::ENDPOINT),
            'default',
            'erp',
            'https://example.test/hook',
            $enabled,
            ['*'],
            1,
            null,
            $timeout,
            $connectTimeout,
            null,
            false,
            1,
            $archived ? $when : null,
            $when,
            $when,
        );
    }
}
