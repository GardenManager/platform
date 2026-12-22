<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports write() of the clients of OpenFGA outside identity, so that no other code writes a tuple of a role.
 * platform-authz, whose TupleStore writes through its client, and tests, which write what their store needs, may call
 * it.
 *
 * @implements Rule<MethodCall>
 */
final class AuthorizationWriteRule implements Rule
{
    private const array CLIENTS = ['GardenManager\Platform\Authz\TupleStore', 'GardenManager\Platform\Authz\OpenFgaClient'];
    private const array WRITERS = ['GardenManager\Identity\\', 'GardenManager\Platform\Authz\\'];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return $node->isFirstClassCallable() ? [] : self::check($node->name, $node->var, $scope);
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public static function check(Expr|Identifier $name, Expr $target, Scope $scope): array
    {
        if (self::mayWrite($scope->getNamespace() . '\\')) {
            return [];
        }
        $names = $name instanceof Identifier ? [$name->toString()] : array_map(static fn($string): string => $string->getValue(), $scope->getType($name)->getConstantStrings());
        if ([] === array_filter($names, static fn(string $method): bool => 'write' === strtolower($method))) {
            return [];
        }
        if ([] === array_intersect(self::CLIENTS, $scope->getType($target)->getObjectClassNames())) {
            return [];
        }

        return [RuleErrorBuilder::message('Only identity writes authorization tuples: a role of a tenant and what it holds are its rows. A service that comes to own types of the authorization model narrows this rule to the types of identity.')
            ->identifier('authz.write')->build()];
    }

    private static function mayWrite(string $namespace): bool
    {
        return str_contains($namespace, '\Tests\\')
            || [] !== array_filter(self::WRITERS, static fn(string $writer): bool => str_starts_with($namespace, $writer));
    }
}
