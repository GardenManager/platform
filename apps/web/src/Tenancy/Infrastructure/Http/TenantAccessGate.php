<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Lets a signed-in user into a tenant page only when the tenant of the URL is one of the user's tenants and active.
 * Any other tenant redirects to the landing page, which lists the user's tenants, with a warning, and is no longer the
 * last-used tenant. A tenant it lets in becomes CurrentTenant and the last-used tenant. A prefetch changes neither the
 * last-used tenant nor the flash messages, since the user has not opened the page, unless it comes from a page of the
 * same tenant, which the user has open: Turbo shows a prefetched page on a click without another request. The links
 * that enter another tenant are not prefetched, so that opening one is a request of its own.
 *
 * The membership gate of each API refuses a principal that is no member of the tenant, which LeaveRevokedTenant turns
 * into the same redirect; this check is what web shows.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class TenantAccessGate
{
    /** After the firewall (8) and the TenantResolver (7). */
    public const int PRIORITY = 6;

    public function __construct(
        private TenantContext $context,
        private MemberTenants $tenants,
        private CheckedTenant $checked,
        private LastUsedTenant $lastUsed,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private UrlMatcherInterface $router,
        private TenantRoutePrefix $prefix,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        $tenantId = $event->isMainRequest() ? $this->context->current() : null;
        $principalId = null === $tenantId ? null : $this->security->getUser()?->getUserIdentifier();
        if (null === $tenantId || null === $principalId) {
            return;
        }

        $request = $event->getRequest();
        $opened = !TurboRequest::isPrefetch($request) || (string) $tenantId === $this->refererTenant($request);
        $tenant = $this->tenants->find($tenantId);
        if (null !== $tenant && $tenant->isActive()) {
            $this->checked->enter($tenant);
            if ($opened) {
                $this->lastUsed->remember($principalId, $tenant->id);
            }

            return;
        }

        $session = $request->hasSession() ? $request->getSession() : null;
        if ($opened) {
            $this->lastUsed->forget($principalId, $tenantId);
        }
        if ($opened && $session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', new TranslatableMessage('tenant.unavailable', domain: 'tenancy'));
        }
        $event->setResponse(new RedirectResponse($this->urls->generate('home_landing'), Response::HTTP_SEE_OTHER));
    }

    /**
     * The tenant of the page of web that sent the request, by its Referer, or null.
     */
    private function refererTenant(Request $request): ?string
    {
        $referer = (string) $request->headers->get('Referer');
        $path = parse_url($referer, PHP_URL_PATH);
        if (parse_url($referer, PHP_URL_HOST) !== $request->getHost() || !is_string($path)) {
            return null;
        }
        try {
            $tenant = $this->router->match($path)[$this->prefix->variable] ?? null;
        } catch (RoutingException) {
            return null;
        }

        return is_string($tenant) ? $tenant : null;
    }
}
