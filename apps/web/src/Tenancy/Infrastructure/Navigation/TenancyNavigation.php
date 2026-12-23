<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Navigation;

use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The settings of the tenant of a tenant page, for everybody who opens it, since each member leaves the tenant there.
 */
final readonly class TenancyNavigation implements NavigationContributor
{
    public function __construct(
        private TenantContext $context,
    ) {}

    public function entries(): iterable
    {
        $tenant = $this->context->current();
        if (null !== $tenant) {
            yield new NavigationEntry(new TranslatableMessage('navigation.settings', domain: 'tenancy'), 'tenancy_settings', 'lucide:settings', order: 90, routeParameters: ['tenant' => (string) $tenant]);
        }
    }
}
