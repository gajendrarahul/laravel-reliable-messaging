<?php

declare(strict_types=1);

/*
 * A separate PHP process for concurrency tests (docs/testing/concurrency-testing.md).
 *
 *     php worker.php <role> <server> <directory>
 *
 * It connects, creates "<directory>/ready-<pid>", waits for "<directory>/go" so
 * that all workers start together, then prints one line of JSON.
 */

use Gajendrarahul\ReliableMessaging\Domain\Message\RecordedMessage;
use Gajendrarahul\ReliableMessaging\Laravel\MessagingManager;
use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Orchestra\Testbench\Foundation\Application;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// The parent always passes exactly these three.
$arguments = $_SERVER['argv'] ?? null;
assert(is_array($arguments));
[$role, $server, $directory] = array_map(
    static fn (mixed $argument): string => is_string($argument) ? $argument : '',
    array_values(array_slice($arguments, 1, 3)),
) + ['', '', ''];

try {
    $app = Application::create();
    $app->register(ReliableMessagingServiceProvider::class);
    $app->make(Repository::class)->set('database.connections.lrm', TestServers::connection($server));
    $app->make(Repository::class)->set('database.default', 'lrm');
    $database = $app->make(DatabaseManager::class)->connection('lrm');
    $database->getPdo();

    touch($directory.'/ready-'.getmypid());
    $deadline = microtime(true) + 60;

    while (! file_exists($directory.'/go')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('The start signal never came.');
        }

        usleep(1000);
        clearstatcache();
    }

    $result = match ($role) {
        'record-loop' => (static function () use ($app): array {
            $messaging = $app->make(MessagingManager::class);

            $recorded = $messaging->transaction(static function () use ($messaging): RecordedMessage {
                $recorded = $messaging->record(new SampleEvent(idempotencyKey: 'same-fact'));
                // Keeps the transaction open so the others have to wait for it.
                usleep(20_000);

                return $recorded;
            });

            return ['id' => $recorded->messageId, 'duplicate' => $recorded->duplicate];
        })(),
        default => throw new InvalidArgumentException("Unknown role {$role}."),
    };
} catch (Throwable $e) {
    $result = ['error' => $e::class.': '.$e->getMessage()];
}

echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
