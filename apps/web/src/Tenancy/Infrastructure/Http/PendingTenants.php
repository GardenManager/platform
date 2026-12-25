<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Tenancy\Application\View\MyTenant;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;

/**
 * Where a user goes who waits for a new tenant: into it once it is active, and to the landing page when it is neither
 * being set up nor failed to be.
 */
final readonly class PendingTenants
{
    public function __construct(
        private UserTenants $tenants,
        private UrlGeneratorInterface $urls,
        private RequestStack $requests,
    ) {}

    /**
     * @return MyTenant|RedirectResponse the tenant to wait for
     *
     * @throws ApiException
     */
    public function next(Ulid $tenantId): MyTenant|RedirectResponse
    {
        $tenant = $this->tenants->find($tenantId);
        if (null !== $tenant && ($tenant->isPending() || $tenant->hasFailed())) {
            return $tenant;
        }
        $active = null !== $tenant && $tenant->isActive();
        $session = $this->requests->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $active
                ? $session->getFlashBag()->add('success', new TranslatableMessage('pending.ready', domain: 'tenancy'))
                : $session->getFlashBag()->add('warning', new TranslatableMessage('tenant.unavailable', domain: 'tenancy'));
        }

        return new RedirectResponse($active ? $this->urls->generate('home_tenant', ['tenant' => (string) $tenantId]) : $this->urls->generate('home_landing'), Response::HTTP_SEE_OTHER);
    }
}
