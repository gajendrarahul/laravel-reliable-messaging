<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan;

use Gajendrarahul\ReliableMessaging\PHPStan\Rules\NoOperatorComparisonOnSignatureRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<NoOperatorComparisonOnSignatureRule>
 */
final class NoOperatorComparisonOnSignatureRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoOperatorComparisonOnSignatureRule;
    }

    public function test_it_flags_operator_comparisons_on_signatures_and_allows_hash_equals(): void
    {
        $this->analyse([__DIR__.'/Fixture/Signature/Verifier.php'], [
            ['Do not compare signature "signature" with "==". Use hash_equals().', 16],
            ['Do not compare signature "expectedSignature" with "===". Use hash_equals().', 21],
            ['Do not compare signature "signatures" with "!==". Use hash_equals().', 26],
            ['Do not compare signature "providedSignature" with "!=". Use hash_equals().', 31],
        ]);
    }
}
