<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Documentation;

use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\HmacSha256Signer;
use Gajendrarahul\ReliableMessaging\Tests\Support\DocExamples;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The receiver code of docs/guides/verifying-signatures.md, against the real signer. */
final class SignatureGuideTest extends TestCase
{
    private const CURRENT = 'whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private const PREVIOUS = 'whsec_ZmVkY2JhOTg3NjU0MzIxMGZlZGNiYTk4NzY1NDMyMTA=';

    private const NOW = 1_800_000_000;

    private const BODY = '{"id":"m1","data":{"name":"Zoë"}}';

    /**
     * @return array<string, array{string}>
     */
    public static function languages(): array
    {
        return ['PHP' => ['php'], 'Python' => ['python'], 'Node.js' => ['node']];
    }

    #[DataProvider('languages')]
    public function test_the_receiver_accepts_what_lrm_signs_and_nothing_else(string $language): void
    {
        $signature = (new HmacSha256Signer)->sign('m1', self::NOW, self::BODY, [
            new SigningSecret(self::CURRENT), new SigningSecret(self::PREVIOUS),
        ])->headers['webhook-signature'];
        $headers = ['webhook-id' => 'm1', 'webhook-timestamp' => (string) self::NOW, 'webhook-signature' => $signature];

        // [secret, headers, body, now, expected]
        $cases = [
            [self::CURRENT, $headers, self::BODY, self::NOW, true],
            [self::PREVIOUS, $headers, self::BODY, self::NOW + 299, true],
            [self::CURRENT, $headers, self::BODY.' ', self::NOW, false],
            [self::CURRENT, $headers, self::BODY, self::NOW + 301, false],
            [self::CURRENT, $headers, self::BODY, self::NOW - 301, false],
            [self::CURRENT, ['webhook-id' => 'm2'] + $headers, self::BODY, self::NOW, false],
            [self::CURRENT, ['webhook-signature' => ''] + $headers, self::BODY, self::NOW, false],
            [self::CURRENT, [], self::BODY, self::NOW, false],
        ];

        $expected = array_column($cases, 4);

        self::assertSame($expected, $language === 'php' ? $this->php($cases) : $this->external($language, $cases));
    }

    /**
     * @param  list<array{string, array<string, string>, string, int, bool}>  $cases
     * @return list<bool>
     */
    private function php(array $cases): array
    {
        $guide = new DocExamples('docs/guides/verifying-signatures.md');
        $guide->run('verify-php');
        $verify = $guide->name('verifyWebhook');
        self::assertIsCallable($verify);

        return array_map(static fn (array $case): bool => (bool) $verify($case[0], $case[1], $case[2], $case[3]), $cases);
    }

    /**
     * @param  list<array{string, array<string, string>, string, int, bool}>  $cases
     * @return list<bool>
     */
    private function external(string $language, array $cases): array
    {
        [$binary, $extension, $harness] = $language === 'python'
            ? ['python3', 'py', "\nimport json, sys\nprint(json.dumps([verify_webhook(s, h or {}, b.encode(), n) for s, h, b, n, _ in json.load(sys.stdin)]))\n"]
            : ['node', 'js', "\nconst cases = JSON.parse(require('node:fs').readFileSync(0, 'utf8'));\nconsole.log(JSON.stringify(cases.map(([s, h, b, n]) => verifyWebhook(s, h, Buffer.from(b), n))));\n"];

        if (trim((string) shell_exec('command -v '.$binary)) === '') {
            self::markTestSkipped("{$binary} is not installed.");
        }

        $code = (new DocExamples('docs/guides/verifying-signatures.md'))->code('verify-'.$language);
        $file = sys_get_temp_dir().'/lrm-verify-'.bin2hex(random_bytes(6)).'.'.$extension;
        file_put_contents($file, $code.$harness);

        try {
            $process = proc_open([$binary, $file], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            fwrite($pipes[0], json_encode($cases, JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), $errors);
        } finally {
            unlink($file);
        }

        $results = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($results);

        return array_values(array_map(boolval(...), $results));
    }
}
