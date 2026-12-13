<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\PHPStan;

use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use ReflectionMethod;
use Symfony\Component\Uid\Ulid;

/**
 * Every public method of a repository, a class or interface whose name ends in Repository, takes the tenant first:
 * Ulid $tenantId, or an entity whose tenantId() returns its tenant. That holds for the methods it inherits or takes
 * from a trait too, such as those of Doctrine's ServiceEntityRepository. A method that spans tenants declares
 * #[CrossTenant] with a constant reason, on itself or on the method it implements; a repository of data that belongs
 * to no tenant declares #[TenantLess] with a constant reason, on itself or on an interface or parent.
 *
 * @implements Rule<InClassNode>
 */
final readonly class RepositoryTenantRule implements Rule
{
    private const string SUFFIX = 'Repository';
    private const string MISSING = '%s must take the tenant first, as Ulid $tenantId or an entity whose tenantId() returns it, or declare #[CrossTenant] with a reason.';

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        $isRepository = ($class->isClass() || $class->isInterface()) && !$class->isAnonymous()
            && str_ends_with($class->getNativeReflection()->getShortName(), self::SUFFIX);
        $errors = [];

        $tenantLess = $this->attributes($node->getOriginalNode()->attrGroups, TenantLess::class, $scope);
        foreach ($tenantLess as $attribute) {
            if (!$this->hasReason($attribute, $scope)) {
                $errors[] = $this->error(sprintf('#[TenantLess] on %s needs a non-empty constant reason.', $class->getName()), 'emptyReason', $attribute->getStartLine());
            }
        }
        $exempt = [] !== $tenantLess || $this->inheritsTenantLess($class);
        $declared = [];

        foreach ($node->getOriginalNode()->getMethods() as $method) {
            $name = $method->name->toString();
            $declared[strtolower($name)] = true;
            $crossTenant = $this->attributes($method->attrGroups, CrossTenant::class, $scope);
            foreach ($crossTenant as $attribute) {
                if (!$isRepository) {
                    $errors[] = $this->error(sprintf('%s::%s() declares #[CrossTenant], but %s is no repository.', $class->getName(), $name, $class->getName()), 'notARepository', $attribute->getStartLine());
                } elseif (!$this->hasReason($attribute, $scope)) {
                    $errors[] = $this->error(sprintf('#[CrossTenant] on %s::%s() needs a non-empty constant reason.', $class->getName(), $name), 'emptyReason', $attribute->getStartLine());
                }
            }
            if ($isRepository && !$exempt && [] === $crossTenant && $method->isPublic() && $this->needsTenant($class, $name, $scope)) {
                $errors[] = $this->error(sprintf(self::MISSING, $class->getName() . '::' . $name . '()'), 'missing', $method->getStartLine());
            }
        }
        if (!$isRepository || $exempt) {
            return $errors;
        }

        foreach ($class->getNativeReflection()->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            if (isset($declared[strtolower($name)])) {
                continue;
            }
            $crossTenant = $method->getAttributes(CrossTenant::class);
            foreach ($crossTenant as $attribute) {
                $arguments = $attribute->getArguments();
                $reason = $arguments['reason'] ?? $arguments[0] ?? null;
                if (!is_string($reason) || '' === trim($reason)) {
                    $errors[] = $this->error(
                        sprintf('#[CrossTenant] on %s::%s(), which it inherits or takes from a trait, needs a non-empty constant reason.', $class->getName(), $name),
                        'emptyReason',
                        $node->getOriginalNode()->getStartLine(),
                    );
                }
            }
            if ([] !== $crossTenant || !$this->needsTenant($class, $name, $scope)) {
                continue;
            }
            $errors[] = $this->error(
                sprintf(self::MISSING, $class->getName() . '::' . $name . '(), which it inherits or takes from a trait,'),
                'missing',
                $node->getOriginalNode()->getStartLine(),
            );
        }

        return $errors;
    }

    /**
     * Whether a public method is neither magic, nor declared cross-tenant where it is inherited from, nor takes the tenant first.
     */
    private function needsTenant(ClassReflection $class, string $method, Scope $scope): bool
    {
        return !str_starts_with($method, '__')
            && !$this->inheritsCrossTenant($class, $method)
            && !$this->takesTenantFirst($class, $method, $scope);
    }

    private function takesTenantFirst(ClassReflection $class, string $method, Scope $scope): bool
    {
        $first = $this->variant($class->getNativeMethod($method))?->getParameters()[0] ?? null;
        if (!$first instanceof ParameterReflection) {
            return false;
        }

        return ('tenantId' === $first->getName() && $this->isUlid($first->getType())) || $this->carriesTenant($first->getType(), $scope);
    }

    private function carriesTenant(Type $type, Scope $scope): bool
    {
        $classes = $type->isNull()->no() ? $type->getObjectClassReflections() : [];
        if (1 !== count($classes) || !$classes[0]->hasMethod('tenantId')) {
            return false;
        }
        $tenantId = $classes[0]->getMethod('tenantId', $scope);
        $returned = $this->variant($tenantId)?->getReturnType();

        return $tenantId->isPublic() && !$tenantId->isStatic() && null !== $returned && $this->isUlid($returned);
    }

    private function variant(ExtendedMethodReflection $method): ?ParametersAcceptor
    {
        $variants = $method->getVariants();

        return 1 === count($variants) ? $variants[0] : null;
    }

    private function isUlid(Type $type): bool
    {
        return $type->isNull()->no() && new ObjectType(Ulid::class)->isSuperTypeOf($type)->yes();
    }

    private function inheritsTenantLess(ClassReflection $class): bool
    {
        return array_any(
            [...$class->getInterfaces(), ...$class->getParents()],
            static fn(ClassReflection $ancestor): bool => [] !== $ancestor->getNativeReflection()->getAttributes(TenantLess::class),
        );
    }

    private function inheritsCrossTenant(ClassReflection $class, string $method): bool
    {
        return array_any(
            [...$class->getInterfaces(), ...$class->getParents()],
            static fn(ClassReflection $ancestor): bool => $ancestor->getNativeReflection()->hasMethod($method)
                && [] !== $ancestor->getNativeReflection()->getMethod($method)->getAttributes(CrossTenant::class),
        );
    }

    /**
     * @param array<AttributeGroup> $groups
     * @param class-string          $name
     *
     * @return list<Attribute>
     */
    private function attributes(array $groups, string $name, Scope $scope): array
    {
        $found = [];
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($name === $scope->resolveName($attribute->name)) {
                    $found[] = $attribute;
                }
            }
        }

        return $found;
    }

    private function hasReason(Attribute $attribute, Scope $scope): bool
    {
        $reason = null;
        foreach ($attribute->args as $index => $argument) {
            if (null !== $argument->name ? 'reason' === $argument->name->toString() : 0 === $index) {
                $reason = $argument;
            }
        }
        $strings = $reason instanceof Arg ? $scope->getType($reason->value)->getConstantStrings() : [];

        return 1 === count($strings) && '' !== trim($strings[0]->getValue());
    }

    private function error(string $message, string $identifier, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier('platformTenancy.repositoryTenant.' . $identifier)->line($line)->build();
    }
}
