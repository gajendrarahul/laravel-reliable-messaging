<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support\Inbox;

use Gajendrarahul\ReliableMessaging\Contracts\InboxProcessor;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingContext;
use Illuminate\Database\DatabaseManager;

/**
 * The processor of the inbox processes started by worker.php. It writes an order for the
 * message (in the processor's transaction), then does what the environment says:
 *
 * - LRM_INBOX_DIE=after-write   kill -9 the process before the transaction commits
 * - LRM_INBOX_HOLD=1            say so with "<dir>/in-processor", then wait for "<dir>/release"
 */
final class RoleProcessor implements InboxProcessor
{
    public function __construct(private readonly DatabaseManager $databases) {}

    public function process(InboxMessage $message, ProcessingContext $context): void
    {
        $this->databases->connection('lrm')->table('orders')->insert(['id' => $this->orderId($message)]);
        $directory = (string) getenv('LRM_INBOX_DIR');

        if (getenv('LRM_INBOX_DIE') === 'after-write') {
            posix_kill((int) getmypid(), SIGKILL);
        }

        if (getenv('LRM_INBOX_HOLD') === '1') {
            touch($directory.'/in-processor');
            $deadline = microtime(true) + 45;

            while (! file_exists($directory.'/release') && microtime(true) < $deadline) {
                usleep(5000);
                clearstatcache();
            }
        }
    }

    private function orderId(InboxMessage $message): int
    {
        $payload = json_decode($message->payload, true);

        return is_array($payload) && is_int($payload['order'] ?? null) ? $payload['order'] : 0;
    }
}
