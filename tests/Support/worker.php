<?php

declare(strict_types=1);

/*
 * A separate PHP process for concurrency tests (docs/testing/concurrency-testing.md).
 *
 *     php worker.php <role> <server> <directory> [argument]
 *
 * It connects, creates "<directory>/ready-<pid>", waits for "<directory>/go" so
 * that all workers start together, creates "<directory>/working-<pid>", does its
 * work, then prints one line of JSON.
 */

use Gajendrarahul\ReliableMessaging\Domain\Message\RecordedMessage;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Laravel\MessagingManager;
use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchRoles;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxRoles;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Orchestra\Testbench\Foundation\Application;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? null;
assert(is_array($arguments));
[$role, $server, $directory, $subject] = array_map(
    static fn (mixed $argument): string => is_string($argument) ? $argument : '',
    array_values(array_slice($arguments, 1, 4)),
) + ['', '', '', ''];

try {
    $app = Application::create();
    $app->register(ReliableMessagingServiceProvider::class);
    $app->make(Repository::class)->set('database.connections.lrm', TestServers::connection($server));
    $app->make(Repository::class)->set('database.default', 'lrm');
    $app->make(Repository::class)->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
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

    touch($directory.'/working-'.getmypid());

    $options = json_decode($subject, true);
    $dispatch = new DispatchRoles($app, $database, $directory, is_array($options) ? $options : []);
    $inbox = new InboxRoles($app, $directory, is_array($options) ? $options : []);

    $result = match ($role) {
        'claim-loop' => $dispatch->claimLoop(),
        'claim-once' => $dispatch->claimOnce(),
        'work' => $dispatch->work(),
        'probe' => $dispatch->probe(),
        'command' => $dispatch->command(),
        'recover-loop' => $dispatch->recoverLoop(),
        'replay' => $dispatch->replay(),
        'prune' => $dispatch->prune(),
        'inbox-work' => $inbox->work(),
        'inbox-recover' => $inbox->recover(),
        'inbox-ingest' => $inbox->ingest(),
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
        'archive' => (static function () use ($app, $subject): array {
            $app->make(MessagingManager::class)->endpoints()
                ->archive(new TenantContext('default', 'lrm'), new EndpointId($subject), 'worker', 'race');

            return ['archived' => true];
        })(),
        default => throw new InvalidArgumentException("Unknown role {$role}."),
    };
} catch (Throwable $e) {
    $result = ['error' => $e::class.': '.$e->getMessage()];
}

echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
