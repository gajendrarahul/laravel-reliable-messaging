<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Engine-specific SQL lives only in Infrastructure\Database
 * (docs/architecture/dependency-rules.md, "Enforcement" item 2).
 *
 * @implements Rule<Node>
 */
final class ForbiddenSqlOutsideDatabaseLayerRule implements Rule
{
    public const PACKAGE_NAMESPACE = 'Gajendrarahul\\ReliableMessaging';

    public const ALLOWED_NAMESPACE = 'Gajendrarahul\\ReliableMessaging\\Infrastructure\\Database';

    /** Namespaces inside the package root that are not package code. */
    public const IGNORED_NAMESPACES = [
        'Gajendrarahul\\ReliableMessaging\\Tests',
        'Gajendrarahul\\ReliableMessaging\\PHPStan',
    ];

    /** @var array<string, string> keyword => regular expression */
    private const KEYWORDS = [
        'FOR UPDATE' => '/\bFOR\s+UPDATE\b/i',
        'SKIP LOCKED' => '/\bSKIP\s+LOCKED\b/i',
        'ON CONFLICT' => '/\bON\s+CONFLICT\b/i',
        'ON DUPLICATE KEY' => '/\bON\s+DUPLICATE\s+KEY\b/i',
        'UTC_TIMESTAMP' => '/\bUTC_TIMESTAMP\b/i',
    ];

    /**
     * @param  list<string>  $ignoredNamespaces
     */
    public function __construct(
        private readonly string $packageNamespace = self::PACKAGE_NAMESPACE,
        private readonly string $allowedNamespace = self::ALLOWED_NAMESPACE,
        private readonly array $ignoredNamespaces = self::IGNORED_NAMESPACES,
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $text = match (true) {
            $node instanceof String_ => $node->value,
            // Literal parts of "...{$var}..." and heredocs. Interpolated values become a space.
            $node instanceof InterpolatedString => implode(' ', array_map(
                static fn (Node $part): string => $part instanceof InterpolatedStringPart ? $part->value : ' ',
                $node->parts,
            )),
            default => null,
        };

        if ($text === null) {
            return [];
        }

        if (! $this->isRestrictedNamespace($scope->getNamespace())) {
            return [];
        }

        $errors = [];
        foreach (self::KEYWORDS as $keyword => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'SQL keyword "%s" is only allowed in the %s namespace.',
                    $keyword,
                    $this->allowedNamespace,
                ))
                    ->identifier('lrm.sqlOutsideDatabaseLayer')
                    ->tip('Move the statement into a dialect or repository class under Infrastructure\\Database.')
                    ->build();
            }
        }

        return $errors;
    }

    private function isRestrictedNamespace(?string $namespace): bool
    {
        if ($namespace === null || ! self::within($namespace, $this->packageNamespace)) {
            return false;
        }

        foreach ([$this->allowedNamespace, ...$this->ignoredNamespaces] as $exempt) {
            if (self::within($namespace, $exempt)) {
                return false;
            }
        }

        return true;
    }

    private static function within(string $namespace, string $root): bool
    {
        return $namespace === $root || str_starts_with($namespace, $root.'\\');
    }
}
