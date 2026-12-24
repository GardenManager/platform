<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FunctionCallableNode;
use PHPStan\Rules\Rule;

/**
 * Reports the first-class callables exit(...), die(...) and dd(...).
 *
 * @implements Rule<FunctionCallableNode>
 */
final class WorkerExitCallableRule implements Rule
{
    public function getNodeType(): string
    {
        return FunctionCallableNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $name = $node->getName();

        return $name instanceof Name ? WorkerExitRule::check($name->toLowerString(), $scope) : [];
    }
}
