<?php

declare(strict_types=1);

namespace GardenManager\Web\Home\Infrastructure\Navigation;

use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Home: the home page of the tenant on a tenant page, else the landing page.
 */
final readonly class HomeNavigation implements NavigationContributor
{
    public function __construct(
        private TenantContext $context,
    ) {}

    public function entries(): iterable
    {
        $tenant = $this->context->current();
        yield null === $tenant
            ? new NavigationEntry(new TranslatableMessage('navigation.landing', domain: 'home'), 'home_landing', 'lucide:house', order: 0, activeRoutePrefixes: ['home_'])
            : new NavigationEntry(new TranslatableMessage('navigation.landing', domain: 'home'), 'home_tenant', 'lucide:house', order: 0, routeParameters: ['tenant' => (string) $tenant]);
    }
}
