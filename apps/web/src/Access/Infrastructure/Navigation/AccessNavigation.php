<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Navigation;

use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The groups of the tenant of a tenant page, for a user who may manage them.
 */
final readonly class AccessNavigation implements NavigationContributor
{
    public function __construct(
        private TenantContext $context,
        private TenantPermissions $permissions,
    ) {}

    public function entries(): iterable
    {
        $tenant = $this->context->current();
        if (null !== $tenant && $this->permissions->holds('can_manage_groups')) {
            yield new NavigationEntry(new TranslatableMessage('navigation.groups', domain: 'access'), 'access_groups', 'lucide:users', order: 85, routeParameters: ['tenant' => (string) $tenant], activeRoutePrefixes: ['access_group']);
        }
    }
}
