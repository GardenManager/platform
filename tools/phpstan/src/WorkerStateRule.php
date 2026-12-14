<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Node\ClassPropertiesNode;
use PHPStan\Node\Property\PropertyWrite;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\TypeUtils;

/**
 * @implements Rule<ClassPropertiesNode>
 */
final class WorkerStateRule implements Rule
{
    public function getNodeType(): string
    {
        return ClassPropertiesNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        if (!ServiceClass::matches($class)) {
            return [];
        }

        foreach ($class->getAttributes() as $attribute) {
            if (WorkerState::class !== $attribute->getName()) {
                continue;
            }
            $reason = $attribute->getArgumentTypes()['reason'] ?? null;
            $strings = $reason?->getConstantStrings() ?? [];
            if (null === $reason || 1 !== count($strings) || !$strings[0]->equals($reason) || '' === trim($strings[0]->getValue())) {
                return [RuleErrorBuilder::message('#[WorkerState] needs a non-blank constant string reason.')
                    ->identifier('workerState.reason')->build()];
            }
        }
        if (ServiceClass::hasExemption($class) || $class->implementsInterface('Symfony\Contracts\Service\ResetInterface')) {
            return [];
        }

        foreach ($node->getPropertyUsages() as $usage) {
            if (!$usage instanceof PropertyWrite || $usage->isPromotedPropertyWrite()) {
                continue;
            }
            $method = $usage->getScope();
            if ('__construct' === strtolower($method->getFunctionName() ?? '') && !$method->isInAnonymousFunction()) {
                continue;
            }
            $fetch = $usage->getFetch();
            if ($fetch instanceof PropertyFetch) {
                if (null === TypeUtils::findThisType($method->getType($fetch->var))) {
                    continue;
                }
            } else {
                $receiver = $fetch->class instanceof Name
                    ? $method->resolveTypeByName($fetch->class)
                    : $method->getType($fetch->class)->getObjectTypeOrClassStringObjectType();
                if (!in_array($class->getName(), $receiver->getObjectClassNames(), true)) {
                    continue;
                }
            }
            $name = $fetch->name;
            if ($name instanceof Identifier && $class->hasNativeProperty($name->toString()) && $class->getNativeProperty($name->toString())->isReadOnly()) {
                continue;
            }

            return [RuleErrorBuilder::message(sprintf(
                '%s writes %s outside its constructor. Implement ResetInterface or declare #[WorkerState] with a reason.',
                $class->getName(),
                $name instanceof Identifier ? '$' . $name->toString() : 'a property',
            ))->identifier('workerState.property')->line($fetch->getStartLine())->build()];
        }

        return [];
    }
}
