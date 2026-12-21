<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\PHPStan;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use Symfony\Component\Uid\AbstractUid;

/**
 * Every command and query carries exactly one permission declaration, and only they carry one:
 * #[NoPermissionRequired] with a constant reason, or #[RequiresPermission] on an object whose id is a public uid property,
 * whose accessChange, a constant bool, only a command sets.
 *
 * @implements Rule<InClassNode>
 */
final readonly class PermissionDeclarationRule implements Rule
{
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        if ($class->isInterface()) {
            return [];
        }
        $isMessage = $class->implementsInterface(Command::class) || $class->implementsInterface(Query::class);
        $declarations = [];
        foreach ($node->getOriginalNode()->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $name = $scope->resolveName($attribute->name);
                if (RequiresPermission::class === $name || NoPermissionRequired::class === $name) {
                    $declarations[] = [$name, $attribute];
                }
            }
        }

        if (!$isMessage) {
            return [] === $declarations ? [] : [$this->error(
                sprintf('%s declares a permission but is neither a Command nor a Query.', $class->getName()),
                'notAMessage',
            )];
        }

        return match (count($declarations)) {
            0 => [$this->error(
                sprintf('%s must declare #[RequiresPermission] or #[NoPermissionRequired].', $class->getName()),
                'missing',
            )],
            1 => NoPermissionRequired::class === $declarations[0][0]
                ? $this->checkReason($class, $declarations[0][1], $scope)
                : $this->checkRequirement($class, $declarations[0][1], $scope),
            default => [$this->error(
                sprintf('%s must carry exactly one permission declaration.', $class->getName()),
                'conflict',
            )],
        };
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function checkReason(ClassReflection $class, Attribute $attribute, Scope $scope): array
    {
        $reason = $this->constantString($this->argument($attribute, 'reason', 0), $scope);

        return null !== $reason && '' !== trim($reason) ? [] : [$this->error(
            sprintf('#[NoPermissionRequired] on %s needs a non-empty constant reason.', $class->getName()),
            'emptyReason',
        )];
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function checkRequirement(ClassReflection $class, Attribute $attribute, Scope $scope): array
    {
        $permission = $this->constantString($this->argument($attribute, 'permission', 0), $scope);
        if (null === $permission || 1 !== preg_match('/^[a-z][a-z0-9_]*$/', $permission)) {
            return [$this->error(
                sprintf('#[RequiresPermission] on %s needs a constant permission such as can_manage_members.', $class->getName()),
                'permission',
            )];
        }
        $objectArgument = $this->argument($attribute, 'object', 1);
        $object = null === $objectArgument ? 'tenant' : $this->constantString($objectArgument, $scope);
        if (null === $object || 1 !== preg_match('/^[a-z][a-z0-9_]*$/', $object)) {
            return [$this->error(
                sprintf('#[RequiresPermission] on %s needs a constant object type such as tenant.', $class->getName()),
                'object',
            )];
        }
        $accessChange = $this->argument($attribute, 'accessChange', 2);
        if (null !== $accessChange) {
            $type = $scope->getType($accessChange->value);
            if (!$type->isTrue()->yes() && !$type->isFalse()->yes()) {
                return [$this->error(
                    sprintf('#[RequiresPermission] on %s needs a constant accessChange, true or false.', $class->getName()),
                    'accessChange',
                )];
            }
            if ($type->isTrue()->yes() && !$class->implementsInterface(Command::class)) {
                return [$this->error(
                    sprintf('%s is no Command, so it changes no access; only a command sets accessChange.', $class->getName()),
                    'accessChangeQuery',
                )];
            }
        }
        $property = $object . 'Id';
        $uid = new ObjectType(AbstractUid::class);
        if (!$class->hasNativeProperty($property)
            || !$class->getNativeProperty($property)->isPublic()
            || !$uid->isSuperTypeOf($class->getNativeProperty($property)->getNativeType())->yes()) {
            return [$this->error(
                sprintf('%s requires %s on a %s, so it needs a public uid property $%s.', $class->getName(), $permission, $object, $property),
                'objectId',
            )];
        }

        return [];
    }

    private function argument(Attribute $attribute, string $name, int $position): ?Arg
    {
        foreach ($attribute->args as $index => $argument) {
            if (null !== $argument->name ? $name === $argument->name->toString() : $position === $index) {
                return $argument;
            }
        }

        return null;
    }

    private function constantString(?Arg $argument, Scope $scope): ?string
    {
        $strings = null === $argument ? [] : $scope->getType($argument->value)->getConstantStrings();

        return 1 === count($strings) ? $strings[0]->getValue() : null;
    }

    private function error(string $message, string $identifier): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier('platformCqrs.permissionDeclaration.' . $identifier)->build();
    }
}
