<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Exception;

use LogicException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

final class MissingPermissionDeclaration extends LogicException implements UnrecoverableExceptionInterface
{
    public static function for(string $messageClass): self
    {
        return new self(sprintf('%s declares neither #[RequiresPermission] nor #[NoPermissionRequired].', $messageClass));
    }
}
