<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Infrastructure\Navigation;

use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The audit log of the tenant of a tenant page.
 */
final readonly class AuditLogNavigation implements NavigationContributor
{
    public function __construct(
        private TenantContext $context,
    ) {}

    public function entries(): iterable
    {
        $tenant = $this->context->current();
        if (null !== $tenant) {
            yield new NavigationEntry(new TranslatableMessage('navigation.audit_log', domain: 'audit_log'), 'audit_log', 'lucide:scroll-text', order: 80, routeParameters: ['tenant' => (string) $tenant]);
        }
    }
}
