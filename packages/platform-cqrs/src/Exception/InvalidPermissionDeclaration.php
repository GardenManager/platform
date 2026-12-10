<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Exception;

use LogicException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

final class InvalidPermissionDeclaration extends LogicException implements UnrecoverableExceptionInterface
{
    public static function bothDeclared(string $messageClass): self
    {
        return new self(sprintf('%s declares both #[RequiresPermission] and #[NoPermissionRequired].', $messageClass));
    }

    public static function noObjectId(string $messageClass, string $property): self
    {
        return new self(sprintf('%s requires a permission on the object in $%s, which is not a public uid property.', $messageClass, $property));
    }
}
