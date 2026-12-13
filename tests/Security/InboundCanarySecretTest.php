<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Security;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxWorker;
use Gajendrarahul\ReliableMessaging\Testing\InboxRequestFactory;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxHttpTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingLogger;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * docs/security/secret-management.md, rule 4, for the inbound flows: a source's secrets have
 * recognizable values, the inbox receives good and bad webhooks and processes them, and then
 * every log line, event, answer to the sender and database row is searched for the secrets in
 * each way they could be written down. Zero hits are allowed.
 */
final class InboundCanarySecretTest extends InboxHttpTestCase
{
    private const KEY = 'canary-key-4Ht8-do-not-leak-this';

    private const OLD_KEY = 'canary-old-9Wp1-do-not-leak-this';

    /**
     * @return array<string, mixed>
     */
    protected function inboxSettings(): array
    {
        return [
            'sources' => ['stripe' => [
                'verifier' => 'standard_webhooks_v1',
                'secrets' => ['whsec_'.base64_encode(self::KEY), 'whsec_'.base64_encode(self::OLD_KEY)],
                'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id'],
                'event_type' => ['from' => 'payload_path', 'path' => 'type'],
            ]],
            'processors' => ['stripe' => ['*' => ScriptedProcessor::class]],
        ];
    }

    /**
     * @return list<string>
     */
    private static function forms(string $key): array
    {
        $base64 = base64_encode($key);

        return array_values(array_unique([
            'whsec_'.$base64,
            $base64,
            rtrim($base64, '='),
            strtr(rtrim($base64, '='), '+/', '-_'),
            bin2hex($key),
            strtoupper(bin2hex($key)),
            $key,
        ]));
    }

    #[DataProvider('engines')]
    public function test_the_secrets_appear_nowhere_after_every_inbound_flow(string $server): void
    {
        $db = $this->httpDatabase($server);
        $logger = new RecordingLogger;
        $this->application()->instance(LoggerInterface::class, $logger);
        $answers = [];
        $current = InboxRequestFactory::standardWebhooks('whsec_'.base64_encode(self::KEY));
        $previous = InboxRequestFactory::standardWebhooks('whsec_'.base64_encode(self::OLD_KEY));
        $stranger = InboxRequestFactory::standardWebhooks('whsec_'.base64_encode(str_repeat('s', 32)));
        $leaky = '{"type":"invoice.paid","note":"'.implode(' ', [...self::forms(self::KEY)]).'"}';

        // Received: with the current secret, with the one being retired, the same one again, and with a changed body.
        $answers[] = $this->send($current->request('{"type":"invoice.paid","id":1}', 'm1'))->getContent();
        $answers[] = $this->send($previous->request('{"type":"invoice.paid","id":2}', 'm2'))->getContent();
        $answers[] = $this->send($current->request('{"type":"invoice.paid","id":1}', 'm1'))->getContent();
        $answers[] = $this->send($current->request('{"type":"invoice.paid","id":9}', 'm1'))->getContent();
        // Refused: a stranger's signature, a signature header with the secret spelled in it, a stale one, a body that is not JSON, and no signature at all.
        $answers[] = $this->send($stranger->request('{"type":"x"}', 'm3'))->getContent();
        $answers[] = $this->send($current->request('{"type":"x"}', 'm4')->with('webhook-signature', 'v1,'.base64_encode(self::KEY)))->getContent();
        $answers[] = $this->send($current->request('{"type":"x"}', 'm5', time() - 86_400))->getContent();
        $answers[] = $this->send($current->request('not json', 'm6'))->getContent();
        $answers[] = $this->send($current->request('{"type":"x"}', 'm7')->with('webhook-signature', null))->getContent();
        // Stored, with the secret in the sender's own payload (the payload is the sender's, and not something LRM added to).
        $this->send($current->request($leaky, 'm8'));
        $leakyId = $db->table('inbox_messages')->where('idempotency_key', 'm8')->value('id');
        self::assertIsString($leakyId);

        // Processed: one fails with a message that names the class only.
        ScriptedProcessor::$behaviour = static function (): void {
            throw new \RuntimeException('processor failed');
        };
        $this->application()->make(InboxWorker::class)->run(new WorkerOptions(memoryMb: 4096, once: true), new StopSignal);

        $haystacks = [
            'logs' => implode("\n", $logger->everything),
            'events' => print_r($this->events->published, true),
            'answers' => implode("\n", $answers),
            'database' => $this->everythingInTheDatabase($db, $leakyId),
        ];

        self::assertNotSame('', $haystacks['logs'], 'The flows logged nothing, so the search proves nothing.');
        self::assertNotSame([], $this->events->published);
        self::assertSame(3, $db->table('inbox_messages')->count());

        foreach ($haystacks as $where => $text) {
            foreach ([...self::forms(self::KEY), ...self::forms(self::OLD_KEY)] as $form) {
                $at = strpos($text, $form);

                self::assertFalse($at, "A secret ({$form}) is in the {$where}, near: ".($at === false ? '' : substr($text, max(0, $at - 150), 300)));
            }
        }
    }

    /**
     * Every row of every table, as text, except the payload of the one message whose body the
     * test filled with the secret itself.
     */
    private function everythingInTheDatabase(Connection $db, string $exceptPayloadOf): string
    {
        $text = '';

        foreach ($db->getSchemaBuilder()->getTables() as $table) {
            foreach ($db->table($table['name'])->get() as $row) {
                $values = (array) $row;

                if ($table['name'] === 'inbox_messages' && ($values['id'] ?? null) === $exceptPayloadOf) {
                    unset($values['payload']);
                }

                $text .= $table['name'].' '.json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE)."\n";
            }
        }

        return $text;
    }
}
