<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Messenger;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Exception\InvalidPermissionDeclaration;
use GardenManager\Platform\Cqrs\Exception\MissingPermissionDeclaration;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Uid\AbstractUid;

/**
 * Reads the permission declaration of a message class once per class.
 */
#[WorkerState(reason: 'The cache holds only attributes and reflection metadata by message class.')]
final class PermissionDeclarations
{
    /** @var array<class-string, RequiresPermission|NoPermissionRequired> */
    private array $declarations = [];

    /** @var array<string, ReflectionProperty|null> */
    private array $objectProperties = [];

    public function of(object $message): RequiresPermission|NoPermissionRequired
    {
        return $this->declarations[$message::class] ??= $this->read($message);
    }

    public function objectOf(object $message, RequiresPermission $declaration): ObjectReference
    {
        $name = $declaration->objectProperty();
        $property = $this->objectProperties[$message::class . '::' . $name] ??= $this->objectProperty($message, $name);
        $id = $property?->getValue($message);
        if (!$id instanceof AbstractUid) {
            throw InvalidPermissionDeclaration::noObjectId($message::class, $name);
        }

        return new ObjectReference($declaration->object, $id);
    }

    private function read(object $message): RequiresPermission|NoPermissionRequired
    {
        $class = new ReflectionClass($message);
        $requires = $class->getAttributes(RequiresPermission::class);
        $none = $class->getAttributes(NoPermissionRequired::class);

        return match (true) {
            [] !== $requires && [] !== $none => throw InvalidPermissionDeclaration::bothDeclared($message::class),
            [] !== $requires => $requires[0]->newInstance(),
            [] !== $none => $none[0]->newInstance(),
            default => throw MissingPermissionDeclaration::for($message::class),
        };
    }

    private function objectProperty(object $message, string $name): ?ReflectionProperty
    {
        if (!property_exists($message, $name)) {
            return null;
        }
        $property = new ReflectionProperty($message, $name);

        return $property->isPublic() && !$property->isStatic() ? $property : null;
    }
}
