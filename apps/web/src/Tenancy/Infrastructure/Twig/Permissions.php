<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Twig;

use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use Twig\Attribute\AsTwigFunction;

/**
 * `holds_permission('can_view_audit_log')`: whether the signed-in user holds the permission in the tenant of the page,
 * for a template that shows an action only to those who may use it.
 */
final readonly class Permissions
{
    public function __construct(
        private TenantPermissions $permissions,
    ) {}

    #[AsTwigFunction('holds_permission')]
    public function holds(string $permission): bool
    {
        return $this->permissions->holds($permission);
    }
}
