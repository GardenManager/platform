<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Rules\Rule;

/**
 * Reports the first-class callable KafkaConsumer::close(...).
 *
 * @implements Rule<MethodCallableNode>
 */
final class KafkaConsumerCloseCallableRule implements Rule
{
    public function getNodeType(): string
    {
        return MethodCallableNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return KafkaConsumerCloseRule::check($node->getName(), $node->getVar(), $scope);
    }
}
