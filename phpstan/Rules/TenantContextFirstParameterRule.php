<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Every public method of a TenantAwareRepository (interface or implementation)
 * takes TenantContext as its first parameter (docs/api/contracts.md,
 * "TenantAwareRepository").
 *
 * @implements Rule<InClassNode>
 */
final class TenantContextFirstParameterRule implements Rule
{
    public const MARKER_INTERFACE = 'Gajendrarahul\\ReliableMessaging\\Contracts\\Tenancy\\TenantAwareRepository';

    public const TENANT_CONTEXT = 'Gajendrarahul\\ReliableMessaging\\Domain\\Tenancy\\TenantContext';

    public function __construct(
        private readonly string $markerInterface = self::MARKER_INTERFACE,
        private readonly string $tenantContextClass = self::TENANT_CONTEXT,
    ) {}

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();

        if ($class->getName() === $this->markerInterface || ! $class->implementsInterface($this->markerInterface)) {
            return [];
        }

        $errors = [];
        foreach ($node->getOriginalNode()->getMethods() as $method) {
            if (! $method->isPublic() || str_starts_with($method->name->toString(), '__')) {
                continue;
            }

            $first = $method->params[0] ?? null;
            $type = $first?->type;

            if ($type instanceof Name && ltrim($type->toString(), '\\') === $this->tenantContextClass) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(sprintf(
                'Public method %s::%s() of a TenantAwareRepository must take %s as its first parameter.',
                $class->getDisplayName(),
                $method->name->toString(),
                $this->tenantContextClass,
            ))
                ->identifier('lrm.tenantContextFirst')
                ->line($method->getStartLine())
                ->build();
        }

        return $errors;
    }
}
