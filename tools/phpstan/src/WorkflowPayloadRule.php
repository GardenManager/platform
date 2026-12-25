<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use Generator;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Reflection\AttributeReflection;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Reports a workflow, activity, signal, query or update method that takes or returns anything the history of a workflow
 * must not keep, tests aside.
 *
 * @implements Rule<InClassMethodNode>
 */
final class WorkflowPayloadRule implements Rule
{
    private const string ACTIVITIES = 'Temporal\Activity\ActivityInterface';
    private const array METHODS = [
        'Temporal\Activity\ActivityMethod',
        'Temporal\Workflow\WorkflowMethod',
        'Temporal\Workflow\WorkflowInit',
        'Temporal\Workflow\SignalMethod',
        'Temporal\Workflow\QueryMethod',
        'Temporal\Workflow\UpdateMethod',
        'Temporal\Workflow\UpdateValidatorMethod',
    ];

    public function getNodeType(): string
    {
        return InClassMethodNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        $method = $node->getMethodReflection();
        $named = static fn(array $names): callable => static fn(AttributeReflection $attribute): bool => in_array($attribute->getName(), $names, true);
        // The SDK takes every public method of an activity class for an activity, but the magic ones.
        $isActivity = $method->isPublic() && !$method->isStatic() && !str_starts_with($method->getName(), '__')
            && array_any($class->getAttributes(), $named([self::ACTIVITIES]));
        if (str_contains($class->getName(), '\Tests\\') || (!$isActivity && !array_any($method->getAttributes(), $named(self::METHODS)))) {
            return [];
        }

        $errors = [];
        $name = $class->getDisplayName() . '::' . $method->getName() . '()';
        $signature = $method->getOnlyVariant();
        foreach ($signature->getParameters() as $parameter) {
            $refused = PayloadType::refused($parameter->getType());
            if (null !== $refused) {
                $errors[] = RuleErrorBuilder::message(sprintf('%s takes %s in $%s. %s', $name, $refused, $parameter->getName(), PayloadType::ALLOWED))
                    ->identifier('workflowPayload.type')->build();
            }
        }
        if ('__construct' === $method->getName()) {
            return $errors;
        }
        $result = $signature->getReturnType();
        if (new ObjectType(Generator::class)->isSuperTypeOf($result)->yes()) {
            $result = $result->getTemplateType(Generator::class, 'TReturn');
        }
        $refused = PayloadType::refused($result);
        if (null !== $refused) {
            $errors[] = RuleErrorBuilder::message(sprintf('%s returns %s. %s', $name, $refused, PayloadType::ALLOWED))
                ->identifier('workflowPayload.type')->build();
        }

        return $errors;
    }
}
