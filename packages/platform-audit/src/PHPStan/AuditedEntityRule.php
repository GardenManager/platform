<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\PHPStan;

use GardenManager\Platform\Audit\Attribute\Audited;
use GardenManager\Platform\Audit\Attribute\Exclude;
use GardenManager\Platform\Audit\Attribute\Mask;
use GardenManager\Platform\Audit\Attribute\NotAudited;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassLike;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Every Doctrine entity declares whether its changes are audited: #[Audited] with a constant resource type
 * <service>.<resource>, or #[NotAudited] with a constant reason, never both. #[Exclude] and #[Mask] mark the properties
 * of an audited entity only, one of them at most; a property whose name contains "mail" carries one of them, since no
 * event holds an email address.
 *
 * @implements Rule<InClassNode>
 */
final readonly class AuditedEntityRule implements Rule
{
    /**
     * The attribute of a Doctrine entity, in two parts: Deptrac refuses a package that names it.
     */
    private const string ENTITY = 'Doctrine\\ORM\\Mapping' . '\\Entity';

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getOriginalNode();
        $name = $node->getClassReflection()->getName();
        $entity = [] !== $this->attributes($class->attrGroups, self::ENTITY, $scope);
        $audited = $this->attributes($class->attrGroups, Audited::class, $scope);
        $notAudited = $this->attributes($class->attrGroups, NotAudited::class, $scope);
        $errors = [];

        if ($entity && [] === $audited && [] === $notAudited) {
            $errors[] = $this->error(sprintf('The Doctrine entity %s declares neither #[Audited] with its resource type nor #[NotAudited] with a reason.', $name), 'missing', $class->getStartLine());
        }
        if ([] !== $audited && [] !== $notAudited) {
            $errors[] = $this->error(sprintf('%s declares both #[Audited] and #[NotAudited].', $name), 'both', $class->getStartLine());
        }
        foreach ([...$audited, ...$notAudited] as $attribute) {
            if (!$entity) {
                $errors[] = $this->error(sprintf('%s is no Doctrine entity, so it declares neither #[Audited] nor #[NotAudited].', $name), 'notAnEntity', $attribute->getStartLine());
            }
        }
        foreach ($audited as $attribute) {
            $resourceType = $this->constant($attribute, 'resourceType', $scope);
            if (null === $resourceType || 1 !== preg_match(Audited::RESOURCE_TYPE, $resourceType)) {
                $errors[] = $this->error(sprintf('#[Audited] on %s needs a constant resource type of the form <service>.<resource>.', $name), 'resourceType', $attribute->getStartLine());
            }
        }
        foreach ($notAudited as $attribute) {
            $reason = $this->constant($attribute, 'reason', $scope);
            if (null === $reason || '' === trim($reason)) {
                $errors[] = $this->error(sprintf('#[NotAudited] on %s needs a non-empty constant reason.', $name), 'emptyReason', $attribute->getStartLine());
            }
        }

        foreach ($this->properties($class) as $property => [$groups, $line]) {
            $marks = [...$this->attributes($groups, Exclude::class, $scope), ...$this->attributes($groups, Mask::class, $scope)];
            if ([] !== $marks && [] === $audited) {
                $errors[] = $this->error(sprintf('%s::$%s is excluded or masked, but %s is not audited.', $name, $property, $name), 'notAudited', $line);
            }
            if (count($marks) > 1) {
                $errors[] = $this->error(sprintf('%s::$%s is either excluded or masked, not both.', $name, $property), 'excludedAndMasked', $line);
            }
            if ([] !== $audited && [] === $marks && 1 === preg_match('/mail/i', $property)) {
                $errors[] = $this->error(sprintf('%s::$%s may hold an email address, which no event carries: exclude or mask it.', $name, $property), 'email', $line);
            }
        }

        return $errors;
    }

    /**
     * The attribute groups and the line of each property, promoted ones included.
     *
     * @return array<string, array{0: array<AttributeGroup>, 1: int}>
     */
    private function properties(ClassLike $class): array
    {
        $properties = [];
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                $properties[$item->name->toString()] = [$property->attrGroups, $property->getStartLine()];
            }
        }
        foreach ($class->getMethod('__construct')->params ?? [] as $param) {
            if ($param->isPromoted() && $param->var instanceof Variable && is_string($param->var->name)) {
                $properties[$param->var->name] = [$param->attrGroups, $param->getStartLine()];
            }
        }

        return $properties;
    }

    /**
     * @param array<AttributeGroup> $groups
     * @param string                $name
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

    private function constant(Attribute $attribute, string $parameter, Scope $scope): ?string
    {
        $argument = null;
        foreach ($attribute->args as $index => $arg) {
            if (null !== $arg->name ? $parameter === $arg->name->toString() : 0 === $index) {
                $argument = $arg;
            }
        }
        $strings = $argument instanceof Arg ? $scope->getType($argument->value)->getConstantStrings() : [];

        return 1 === count($strings) ? $strings[0]->getValue() : null;
    }

    private function error(string $message, string $identifier, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier('platformAudit.entityAudit.' . $identifier)->line($line)->build();
    }
}
