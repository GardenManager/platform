<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A permission of the tenant that a member holds, with every source of it.
 */
final readonly class HeldPermission
{
    /**
     * @param list<PermissionSource> $sources
     */
    public function __construct(
        public string $permission,
        public array $sources,
    ) {}
}
