<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Navigation;

use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The members, the invitations, the groups and the roles of the tenant of a tenant page, one entry for a user who may see the members, as
 * everyone who manages one of them does. The tabs of its pages lead to the others.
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
        if (null !== $tenant && $this->permissions->holds('can_view_members')) {
            yield new NavigationEntry(new TranslatableMessage('navigation.access', domain: 'access'), 'access_members', 'lucide:users', order: 85, routeParameters: ['tenant' => (string) $tenant], activeRoutePrefixes: ['access_']);
        }
    }
}
