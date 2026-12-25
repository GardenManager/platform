<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PHPStan\Reflection\AttributeReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\Type;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;

/**
 * What the history of a workflow may keep, which it does in clear text: ids, enums, integers, booleans, times and
 * classes marked with #[WorkflowPayload], which hold nothing else.
 */
final class PayloadType
{
    public const string MARKER = 'GardenManager\Platform\Temporal\Workflow\WorkflowPayload';
    public const string ALLOWED = 'The history of the workflow keeps it in clear text, so only Ulid, UuidV5, backed enums, int, bool, DateTimeImmutable and classes marked #[WorkflowPayload] are allowed.';

    private const array CLASSES = ['Symfony\Component\Uid\Ulid', 'Symfony\Component\Uid\UuidV5', 'DateTimeImmutable'];

    /**
     * The part of the type that is not allowed, or null when all of it is.
     */
    public static function refused(Type $type): ?string
    {
        foreach (TypeUtils::flattenTypes($type) as $part) {
            if ($part->isNull()->yes() || $part->isVoid()->yes() || $part->isInteger()->yes() || $part->isBoolean()->yes()) {
                continue;
            }
            $classes = $part->getObjectClassReflections();
            if ([] === $classes || !array_all($classes, self::allows(...))) {
                return $part->describe(VerbosityLevel::typeOnly());
            }
        }

        return null;
    }

    public static function isMarked(ClassReflection $class): bool
    {
        return array_any($class->getAttributes(), static fn(AttributeReflection $attribute): bool => self::MARKER === $attribute->getName());
    }

    private static function allows(ClassReflection $class): bool
    {
        return in_array($class->getName(), self::CLASSES, true) || $class->isBackedEnum() || self::isMarked($class);
    }
}
