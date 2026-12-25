<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use Generator;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Reflection\AttributeReflection;
use PHPStan\Reflection\ClassReflection;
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
        if (str_contains($class->getName(), '\Tests\\') || !array_any($class->getAncestors(), static fn(ClassReflection $declaring): bool => self::declares($declaring, $method->getName()))) {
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

    /**
     * Whether the class or interface makes its method one that Temporal calls.
     */
    private static function declares(ClassReflection $class, string $name): bool
    {
        if (!$class->hasNativeMethod($name)) {
            return false;
        }
        $method = $class->getNativeMethod($name);
        // The SDK takes every public method of an activity class for an activity, but the magic ones.
        $isActivity = $method->isPublic() && !$method->isStatic() && !str_starts_with($name, '__');

        return ($isActivity && self::hasOneOf($class->getAttributes(), [self::ACTIVITIES])) || self::hasOneOf($method->getAttributes(), self::METHODS);
    }

    /**
     * The SDK also takes an attribute that extends its own, as LocalActivityInterface does.
     *
     * @param list<AttributeReflection> $attributes
     * @param list<string>              $names
     */
    private static function hasOneOf(array $attributes, array $names): bool
    {
        return array_any($attributes, static fn(AttributeReflection $attribute): bool => array_any(
            $names,
            static fn(string $name): bool => new ObjectType($name)->isSuperTypeOf(new ObjectType($attribute->getName()))->yes(),
        ));
    }
}
