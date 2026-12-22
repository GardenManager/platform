<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;

/**
 * A permission that a role may hold, with the translation keys of its label and its description, whose texts are the
 * client's: `common.permission.<name>.label`, the name without its `can_`.
 */
final readonly class RolePermissionView
{
    public function __construct(
        public string $permission,
        public string $labelKey,
        public string $descriptionKey,
    ) {}

    public static function of(RolePermission $permission): self
    {
        $key = 'common.permission.' . substr($permission->value, strlen('can_'));

        return new self($permission->value, $key . '.label', $key . '.description');
    }
}
