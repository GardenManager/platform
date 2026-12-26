<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Tenancy\Application\View\MyTenant;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Lets a signed-in user into a tenant page only when the tenant of the URL is one of the user's tenants and active.
 * Any other tenant redirects to the landing page, which lists the user's tenants, with a warning that says why, and is no longer the
 * last-used tenant. A tenant it lets in becomes CurrentTenant and the last-used tenant. A prefetch that does not open
 * the page, by OpenedPages, changes neither the last-used tenant nor the flash messages. The links that enter another
 * tenant are not prefetched, so that opening one is a request of its own. ReportTenantSwitch reports a tenant that was
 * not the last-used one.
 *
 * The membership gate of each API refuses a principal that may not view the tenant, neither a member nor an admin of
 * its organization, which LeaveRevokedTenant turns into the same redirect; this check is what web shows.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class TenantAccessGate
{
    /** After the firewall (8) and the TenantResolver (7). */
    public const int PRIORITY = 6;

    public function __construct(
        private TenantContext $context,
        private UserTenants $tenants,
        private CheckedTenant $checked,
        private LastUsedTenant $lastUsed,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private OpenedPages $pages,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        $tenantId = $event->isMainRequest() ? $this->context->current() : null;
        $principalId = null === $tenantId ? null : $this->security->getUser()?->getUserIdentifier();
        if (null === $tenantId || null === $principalId) {
            return;
        }

        $request = $event->getRequest();
        $opened = $this->pages->opens($request, $tenantId);
        $tenant = $this->tenants->find($tenantId);
        if (null !== $tenant && $tenant->isActive()) {
            $this->checked->enter($tenant);
            if ($opened) {
                $changed = $this->lastUsed->remember($principalId, $tenant->id);
                if ($changed) {
                    ReportTenantSwitch::afterResponse($request, $tenant->id);
                }
            }

            return;
        }

        $session = $request->hasSession() ? $request->getSession() : null;
        if ($opened) {
            $this->lastUsed->forget($principalId, $tenantId);
        }
        if ($opened && $session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', $tenant?->refusal() ?? MyTenant::refusalOf(null));
        }
        $event->setResponse(new RedirectResponse($this->urls->generate('home_landing'), Response::HTTP_SEE_OTHER));
    }
}
