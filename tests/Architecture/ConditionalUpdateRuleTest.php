<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Architecture;

use Gajendrarahul\ReliableMessaging\Tests\Architecture\Support\ImportScanner;
use PHPUnit\Framework\TestCase;

/**
 * docs/database/mysql-strategy.md, "Affected rows": every UPDATE sets
 * updated_at, so "0 rows affected" always means "not matched".
 */
final class ConditionalUpdateRuleTest extends TestCase
{
    public function test_every_update_statement_in_the_database_layer_sets_updated_at(): void
    {
        $offenders = [];

        foreach (ImportScanner::phpFiles(dirname(__DIR__, 2).'/src/Infrastructure/Database') as $file) {
            foreach ($this->offending((string) file_get_contents($file)) as $statement) {
                $offenders[] = basename($file).': '.$statement;
            }
        }

        self::assertSame([], $offenders);
    }

    public function test_the_scan_catches_a_statement_without_updated_at(): void
    {
        self::assertCount(1, $this->offending('<?php $a = "UPDATE t SET status = ? WHERE id = ?";'));
        self::assertCount(0, $this->offending('<?php $a = "UPDATE t SET status = ?, updated_at = now() WHERE id = ?";'));
    }

    /**
     * @return list<string> string literals that are UPDATE statements without updated_at
     */
    private function offending(string $code): array
    {
        $found = [];

        foreach (\PhpToken::tokenize($code) as $token) {
            if (! $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                continue;
            }

            $text = trim($token->text, "\"' \n");

            if (preg_match('/\A\s*UPDATE\s+\S+\s+SET\b/i', $text) === 1 && ! str_contains($text, 'updated_at')) {
                $found[] = $text;
            }
        }

        return $found;
    }
}
