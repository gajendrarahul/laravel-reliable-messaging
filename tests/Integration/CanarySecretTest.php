<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Endpoints\EndpointManager;
use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointChanges;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\LoopbackGuard;
use Illuminate\Database\Connection;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * docs/security/secret-management.md, rule 4: a secret with a recognizable value goes
 * through every outbound flow, failures included, and then every log line, event,
 * exception and database row (except the encrypted column) is searched for it in each
 * way it could be written down. Zero hits are allowed.
 *
 * The inbound half is added with the inbox.
 */
final class CanarySecretTest extends HttpDeliveryTestCase
{
    /** 32 bytes that spell something, so that a stray copy of the key itself is found too. */
    private const KEY = 'canary-key-7Qx9-do-not-leak-this';

    private const OTHER_KEY = 'canary-old-3Zk2-do-not-leak-this';

    /** @var list<string> */
    private array $thrown = [];

    /**
     * @return list<string> every way the secret could end up written: the whole thing, its base64 (with and without padding, URL-safe, escaped for JSON), its hex, and the key as text
     */
    private static function forms(string $key): array
    {
        $base64 = base64_encode($key);

        return array_values(array_unique([
            'whsec_'.$base64,
            $base64,
            rtrim($base64, '='),
            strtr(rtrim($base64, '='), '+/', '-_'),
            str_replace('/', '\\/', $base64),
            bin2hex($key),
            strtoupper(bin2hex($key)),
            $key,
        ]));
    }

    #[DataProvider('engines')]
    public function test_the_secret_appears_nowhere_after_every_outbound_flow(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        config()->set('reliable-messaging.security.allowed_ports', [443, $receiver->port]);
        $cipher = $this->application()->make(SecretCipher::class);
        $canary = new SigningSecret('whsec_'.base64_encode(self::KEY));
        $old = new SigningSecret('whsec_'.base64_encode(self::OTHER_KEY));
        $leaky = rawurlencode(implode(' ', [...self::forms(self::KEY), ...self::forms(self::OTHER_KEY)]));
        $withCanary = [
            'secret_encrypted' => $cipher->encrypt($canary),
            'previous_secret_encrypted' => $cipher->encrypt($old),
            'previous_secret_expires_at' => '2099-01-01 00:00:00',
        ];

        // Deliveries: a success, a receiver that echoes everything back (the signatures too), a permanent
        // error that echoes, a redirect, a refused connection, an address that is not allowed, and a secret that cannot be read.
        $this->sendTo($db, $receiver->url('/hook'), $withCanary);
        $this->sendTo($db, $receiver->url("/echo?status=500&text={$leaky}"), $withCanary);
        $this->sendTo($db, $receiver->url("/status/400?body={$leaky}"), $withCanary);
        $this->sendTo($db, $receiver->url("/redirect?status=302&to=https%3A%2F%2Fexample.test%2F%3Fkey%3D{$leaky}"), $withCanary);
        $this->sendTo($db, 'https://receiver.test:1/'.$leaky, $withCanary);
        $this->application()->instance(DestinationGuard::class, new LoopbackGuard(['10.0.0.1']));
        $this->sendTo($db, $receiver->url('/hook'), $withCanary);
        $this->sendTo($db, $receiver->url('/hook'), ['secret_encrypted' => 'this is not a ciphertext']);

        // Management: the canary is supplied by the host, then rotated, with an invalid one in between.
        $manager = $this->application()->make(EndpointManager::class);
        $tenant = new TenantContext('default', 'lrm');
        $created = $manager->create($tenant, new EndpointDefinition('canary', $receiver->url('/hook'), ['*'], secret: $canary), 'user:1');
        $manager->update($tenant, $created->id, EndpointChanges::none()->withUrl($receiver->url('/changed')), 'user:2');
        $rotated = $manager->rotateSecret($tenant, $created->id, 'user:3', 3600, $old->reveal());
        $this->attempt(fn () => $manager->rotateSecret($tenant, $created->id, 'user:4', 3600, 'whsec_'.base64_encode(self::KEY).'!not-base64'));
        $this->attempt(fn () => new SigningSecret('whsec_'.base64_encode(self::KEY).'###'));
        $this->attempt(fn () => $cipher->decrypt('garbage '.implode(' ', self::forms(self::KEY))));
        $manager->archive($tenant, $created->id, 'user:5', 'done');

        self::assertSame(['whsec_'.base64_encode(self::OTHER_KEY)], [$rotated->secret], 'The one disclosure is the returned value.');

        $haystacks = [
            'logs' => implode("\n", $this->logger->everything),
            'events' => print_r($this->events->published, true),
            'exceptions' => implode("\n", $this->thrown),
            'database' => $this->everythingInTheDatabase($db),
        ];

        self::assertNotSame('', $haystacks['logs'], 'The flows logged nothing, so the search proves nothing.');
        self::assertNotSame([], $this->events->published);
        self::assertNotSame([], $this->thrown);

        foreach ($haystacks as $where => $text) {
            foreach ([...self::forms(self::KEY), ...self::forms(self::OTHER_KEY)] as $form) {
                $at = strpos($text, $form);

                self::assertFalse($at, "The secret ({$form}) is in the {$where}, near: ".($at === false ? '' : substr($text, max(0, $at - 150), 300)));
            }
        }
    }

    /**
     * Every row of every table, as text, without the columns that hold ciphertext, and without the
     * URL of the endpoints this test wrote itself: its path carries the text that the receiver echoes
     * back, which is this test's input and not something LRM stored.
     */
    private function everythingInTheDatabase(Connection $db): string
    {
        $text = '';

        foreach ($db->getSchemaBuilder()->getTables() as $table) {
            foreach ($db->table($table['name'])->get() as $row) {
                $values = array_diff_key((array) $row, ['secret_encrypted' => 1, 'previous_secret_encrypted' => 1] + ($table['name'] === 'webhook_endpoints' ? ['url' => 1] : []));
                $text .= $table['name'].' '.json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE)."\n";
            }
        }

        // The only place the key may be is the ciphertext, and it must not be readable there.
        foreach ($db->table('webhook_endpoints')->get(['secret_encrypted', 'previous_secret_encrypted']) as $row) {
            foreach ((array) $row as $ciphertext) {
                self::assertStringNotContainsString(self::KEY, (string) $ciphertext);
                self::assertStringNotContainsString(base64_encode(self::KEY), (string) $ciphertext);
            }
        }

        return $text;
    }

    private function attempt(\Closure $action): void
    {
        try {
            $action();
            self::fail('It should have been refused.');
        } catch (\Throwable $e) {
            if ($e instanceof AssertionFailedError) {
                throw $e;
            }

            $this->thrown[] = $e::class.' '.$e->getMessage()."\n".$e->getTraceAsString();
        }
    }
}
