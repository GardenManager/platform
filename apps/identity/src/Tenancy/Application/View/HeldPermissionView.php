<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

/**
 * A permission of the tenant that a member holds, with every way the member holds it.
 */
final readonly class HeldPermissionView
{
    /**
     * @param list<PermissionSourceView> $sources at least one
     */
    public function __construct(
        public string $permission,
        public array $sources,
    ) {}
}
