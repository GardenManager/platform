<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Reports a use of write() of the clients of OpenFGA outside identity, so that no other code writes a tuple of a role:
 * the call, its first-class callable and the callable array. platform-authz, whose TupleStore writes through its
 * client, and tests, which write what their store needs, may call it.
 *
 * @implements Rule<Expr>
 */
final class AuthorizationWriteRule implements Rule
{
    private const array CLIENTS = ['GardenManager\Platform\Authz\TupleStore', 'GardenManager\Platform\Authz\OpenFgaClient'];
    private const array WRITERS = ['GardenManager\Identity\\', 'GardenManager\Platform\Authz\\'];

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        [$target, $name] = self::method($node);
        if (null === $target || null === $name || self::mayWrite($scope->getNamespace() . '\\')) {
            return [];
        }
        $names = $name instanceof Identifier ? [$name->toString()] : array_map(static fn($string): string => $string->getValue(), $scope->getType($name)->getConstantStrings());
        if ([] === array_filter($names, static fn(string $method): bool => 'write' === strtolower($method))) {
            return [];
        }
        $type = $scope->getType($target);
        foreach (self::CLIENTS as $client) {
            if (new ObjectType($client)->isSuperTypeOf($type)->yes()) {
                return [RuleErrorBuilder::message('Only identity writes authorization tuples: a role of a tenant and what it holds are its rows. A service that comes to own types of the authorization model narrows this rule to the types of identity.')
                    ->identifier('authz.write')->build()];
            }
        }

        return [];
    }

    /**
     * The object and the name of the method that the expression calls or makes a callable of.
     *
     * @return array{Expr|null, Expr|Identifier|null}
     */
    private static function method(Node $node): array
    {
        if ($node instanceof MethodCall) {
            return $node->isFirstClassCallable() ? [null, null] : [$node->var, $node->name];
        }
        if ($node instanceof MethodCallableNode) {
            return [$node->getVar(), $node->getName()];
        }
        if (!$node instanceof Array_ || 2 !== count($node->items)) {
            return [null, null];
        }
        [$target, $name] = array_values($node->items);

        return null !== $target->key || null !== $name->key || $target->unpack || $name->unpack ? [null, null] : [$target->value, $name->value];
    }

    private static function mayWrite(string $namespace): bool
    {
        return str_contains($namespace, '\Tests\\')
            || [] !== array_filter(self::WRITERS, static fn(string $writer): bool => str_starts_with($namespace, $writer));
    }
}
