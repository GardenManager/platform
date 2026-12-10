<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A message handler is a final class.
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
        if ($class->isFinal() || [] === $class->getNativeReflection()->getAttributes(AsMessageHandler::class)) {
            return [];
        }

        return [RuleErrorBuilder::message(sprintf('The message handler %s must be final.', $class->getName()))
            ->identifier('platformCqrs.handler.final')
            ->build()];
    }
}
