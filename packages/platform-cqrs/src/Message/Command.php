<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Message;

use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * A message for the command bus. It declares #[RequiresPermission] or #[NoPermissionRequired].
 */
interface Command
{
    public Principal $principal { get; }
}
