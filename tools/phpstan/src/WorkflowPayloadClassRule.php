<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports a class marked #[WorkflowPayload] that holds anything the history of a workflow must not keep, or that could
 * give the serializer more than its properties: a method, a parent or a subclass.
 *
 * @implements Rule<InClassNode>
 */
final class WorkflowPayloadClassRule implements Rule
{
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        if (!PayloadType::isMarked($class)) {
            return [];
        }

        $errors = [];
        $reflection = $class->getNativeReflection();
        $methods = array_filter($reflection->getMethods(), static fn($method): bool => !$method->isConstructor());
        if (!$class->isFinalByKeyword() || !$class->isReadOnly() || null !== $class->getParentClass() || [] !== $methods) {
            $errors[] = RuleErrorBuilder::message(sprintf('%s is a #[WorkflowPayload], so it is a final readonly class without a parent and without methods but its constructor.', $class->getDisplayName()))
                ->identifier('workflowPayload.class')->build();
        }
        foreach ($reflection->getProperties() as $property) {
            $refused = PayloadType::refused($class->getNativeProperty($property->getName())->getReadableType());
            if (null !== $refused) {
                $errors[] = RuleErrorBuilder::message(sprintf('%s holds %s in $%s. %s', $class->getDisplayName(), $refused, $property->getName(), PayloadType::ALLOWED))
                    ->identifier('workflowPayload.type')->build();
            }
        }

        return $errors;
    }
}
