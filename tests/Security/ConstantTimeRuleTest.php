<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Security;

use PHPUnit\Framework\TestCase;

/**
 * docs/security/hmac-signatures.md: a signature is compared with hash_equals(),
 * never with ==, === or the like, which stop at the first different byte and so
 * tell an attacker how much of a guess was right.
 */
final class ConstantTimeRuleTest extends TestCase
{
    public function test_no_comparison_operator_touches_something_named_after_a_signature(): void
    {
        $offences = [];

        foreach ($this->sources() as $path => $code) {
            foreach ($this->offences($code) as $line => $text) {
                $offences[] = "{$path}:{$line}: {$text}";
            }
        }

        self::assertSame([], $offences, 'Compare signatures with hash_equals().');
    }

    public function test_the_scan_finds_a_violation(): void
    {
        $code = "<?php\nfinal class Bad {\n    public function ok(string \$signature, string \$expected): bool\n    {\n        return \$signature === \$expected;\n    }\n"
            ."    public function ok2(string \$a, string \$computedSignature): bool\n    {\n        return \$a != \$computedSignature;\n    }\n"
            ."    public function fine(string \$a, string \$b): bool\n    {\n        return hash_equals(\$a, \$b) && \$a === 'x';\n    }\n}\n";

        self::assertSame([5, 9], array_keys($this->offences($code)));
    }

    /**
     * @return array<int, string> the lines that compare a signature with an operator, by line number
     */
    private function offences(string $code): array
    {
        $lines = explode("\n", $code);
        $found = [];

        foreach (token_get_all($code) as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_IS_EQUAL, T_IS_IDENTICAL, T_IS_NOT_EQUAL, T_IS_NOT_IDENTICAL, T_SPACESHIP], true)) {
                continue;
            }

            $line = $lines[$token[2] - 1];

            if (preg_match('/\$\w*(?:signature|digest|mac)\w*\s*(?:===?|!==?|<=>|<>)|(?:===?|!==?|<=>|<>)\s*\$\w*(?:signature|digest|mac)\w*/i', $line) === 1) {
                $found[$token[2]] = trim($line);
            }
        }

        return $found;
    }

    public function test_the_verifier_uses_hash_equals(): void
    {
        self::assertStringContainsString('hash_equals(', (string) file_get_contents(__DIR__.'/../../src/Infrastructure/Security/StandardWebhooksVerifier.php'));
    }

    /**
     * @return \Generator<string, string>
     */
    private function sources(): \Generator
    {
        $root = realpath(__DIR__.'/../../src/Infrastructure/Security');

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator((string) $root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                yield $file->getPathname() => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
