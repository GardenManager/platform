<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use ReflectionMethod;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A message handler, marked on the class or on a method, is a final class.
 *
 * @implements Rule<InClassNode>
 */
final readonly class MessageHandlerRule implements Rule
{
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        $native = $class->getNativeReflection();
        $isHandler = [] !== $native->getAttributes(AsMessageHandler::class) || array_any(
            $native->getMethods(),
            static fn(ReflectionMethod $method): bool => [] !== $method->getAttributes(AsMessageHandler::class),
        );
        if ($class->isFinal() || !$isHandler) {
            return [];
        }

        return [RuleErrorBuilder::message(sprintf('The message handler %s must be final.', $class->getName()))
            ->identifier('platformCqrs.handler.final')
            ->build()];
    }
}
