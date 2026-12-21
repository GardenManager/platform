<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Navigation;

use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The settings of the tenant of a tenant page, for a user who may manage the tenant.
 */
final readonly class TenancyNavigation implements NavigationContributor
{
    public function __construct(
        private TenantContext $context,
        private TenantPermissions $permissions,
    ) {}

    public function entries(): iterable
    {
        $tenant = $this->context->current();
        if (null !== $tenant && $this->permissions->holds('can_manage_tenant')) {
            yield new NavigationEntry(new TranslatableMessage('navigation.settings', domain: 'tenancy'), 'tenancy_settings', 'lucide:settings', order: 90, routeParameters: ['tenant' => (string) $tenant]);
        }
    }
}
