<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Exception;

use LogicException;

final class MissingPermissionDeclaration extends LogicException
{
    public static function for(string $messageClass): self
    {
        return new self(sprintf('%s declares neither #[RequiresPermission] nor #[NoPermissionRequired].', $messageClass));
    }
}
