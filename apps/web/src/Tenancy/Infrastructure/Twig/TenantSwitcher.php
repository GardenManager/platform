<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Twig;

use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * The props of Shell:TenantSwitcher for the signed-in user: the tenant of the page, the first page of the user's
 * tenants, each with its status and marked when the user reaches it only as an admin of its organization, the landing page, which lists them
 * all, and, in a self sign-up cell, the new organization. The tenant of the
 * page is the current page on its home page and only current on its other pages, as the sidebar marks its entries.
 */
final readonly class TenantSwitcher
{
    public function __construct(
        private TenancyApi $api,
        private TenantContext $context,
        private CurrentTenant $current,
        private UrlGeneratorInterface $urls,
        private RequestStack $requests,
        #[Autowire(param: 'tenancy.self_signup')]
        private bool $selfSignUp,
    ) {}

    /**
     * @return array{current: ?string, items: list<array{label: string, url: string, current: 'page'|'true'|'false', administered: bool, status: string}>, more: bool, allUrl: string, createUrl: ?string}
     */
    #[AsTwigFunction('tenancy_switcher')]
    public function props(): array
    {
        $tenantId = $this->context->current();
        $current = null === $tenantId ? null : $this->current->get();
        $page = $this->api->myTenants();
        $items = [];
        foreach ($page->items as $tenant) {
            $items[] = [
                'label' => $tenant->name,
                'url' => $this->urls->generate('home_tenant', ['tenant' => (string) $tenant->id]),
                'current' => match (true) {
                    null === $current || !$current->id->equals($tenant->id) => 'false',
                    'home_tenant' === $this->requests->getMainRequest()?->attributes->get('_route') => 'page',
                    default => 'true',
                },
                'administered' => $tenant->isAdministered(),
                'status' => $tenant->status,
            ];
        }

        return [
            'current' => $current?->name,
            'items' => $items,
            'more' => null !== $page->next,
            'allUrl' => $this->urls->generate('home_landing'),
            'createUrl' => $this->selfSignUp ? $this->urls->generate('tenancy_organization_create') : null,
        ];
    }
}
