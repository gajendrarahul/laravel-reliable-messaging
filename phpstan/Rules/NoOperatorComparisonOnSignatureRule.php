<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Identifier;
use PhpParser\Node\VarLikeIdentifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Signatures are compared with hash_equals() only, never with an operator
 * (threat T20 in docs/security/threat-model.md). Both loose (==, !=) and
 * strict (===, !==) comparisons leak timing. Comparing with null, true or
 * false is allowed, because it reveals nothing about the value.
 *
 * @implements Rule<BinaryOp>
 */
final class NoOperatorComparisonOnSignatureRule implements Rule
{
    public function getNodeType(): string
    {
        return BinaryOp::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof BinaryOp\Equal
            && ! $node instanceof BinaryOp\NotEqual
            && ! $node instanceof BinaryOp\Identical
            && ! $node instanceof BinaryOp\NotIdentical
        ) {
            return [];
        }

        if ($this->isConstantLiteral($node->left) || $this->isConstantLiteral($node->right)) {
            return [];
        }

        $name = $this->signatureName($node->left) ?? $this->signatureName($node->right);
        if ($name === null) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Do not compare signature "%s" with "%s". Use hash_equals().',
                $name,
                $node->getOperatorSigil(),
            ))
                ->identifier('lrm.signatureComparison')
                ->build(),
        ];
    }

    private function signatureName(Expr $expr): ?string
    {
        $name = match (true) {
            $expr instanceof Expr\Variable => is_string($expr->name) ? $expr->name : null,
            $expr instanceof Expr\PropertyFetch, $expr instanceof Expr\NullsafePropertyFetch => $expr->name instanceof Identifier ? $expr->name->toString() : null,
            $expr instanceof Expr\StaticPropertyFetch => $expr->name instanceof VarLikeIdentifier ? $expr->name->toString() : null,
            $expr instanceof Expr\ArrayDimFetch => $this->signatureName($expr->var),
            default => null,
        };

        return $name !== null && stripos($name, 'signature') !== false ? $name : null;
    }

    private function isConstantLiteral(Expr $expr): bool
    {
        return $expr instanceof Expr\ConstFetch
            && in_array(strtolower($expr->name->toString()), ['null', 'true', 'false'], true);
    }
}
