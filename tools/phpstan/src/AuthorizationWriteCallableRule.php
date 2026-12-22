<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Rules\Rule;

/**
 * Reports the first-class callable write(...) of the clients of OpenFGA.
 *
 * @implements Rule<MethodCallableNode>
 */
final class AuthorizationWriteCallableRule implements Rule
{
    public function getNodeType(): string
    {
        return MethodCallableNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return AuthorizationWriteRule::check($node->getName(), $node->getVar(), $scope);
    }
}
