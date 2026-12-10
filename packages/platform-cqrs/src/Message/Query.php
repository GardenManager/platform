<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Message;

use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * A message for the query bus whose handler returns a TResult. It declares #[RequiresPermission] or #[NoPermissionRequired].
 *
 * @template-covariant TResult
 */
interface Query
{
    public Principal $principal { get; }
}
