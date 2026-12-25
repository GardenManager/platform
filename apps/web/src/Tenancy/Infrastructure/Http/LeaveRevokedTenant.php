<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Tenancy\Application\View\MyTenant;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * When a service API refuses the signed-in user a tenant with the problem tenant-access-revoked, or a member of it because it
 * is suspended or being deleted, forgets that tenant
 * as the last-used one, reports no switch to it and redirects to the landing page, which lists the user's tenants, with
 * a warning, as TenantAccessGate does for a tenant that is not one of the user's. The tenant is that of the URL of the
 * call, else that of the page. A Live Component follows the redirect with a visit of the landing page. A prefetch
 * changes neither the last-used tenant nor the flash messages, unless it comes from a page of the same tenant
 * (OpenedPages).
 *
 * The refusal may be wrapped, as Twig wraps an exception of a template.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class LeaveRevokedTenant
{
    /** After the login restarts on a refused token (16), before PresentApiFailures (8). */
    public const int PRIORITY = 12;
    /** The statuses of the tenant that the problem types tell; null for a tenant that is none of the user's. */
    private const array REFUSALS = ['tenant-access-revoked' => null, 'tenant-suspended' => MyTenant::SUSPENDED, 'tenant-deleting' => MyTenant::DELETING];

    public function __construct(
        private LastUsedTenant $lastUsed,
        private TenantContext $context,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private OpenedPages $pages,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(ExceptionEvent $event): void
    {
        $refusal = self::refusal($event->getThrowable());
        $principalId = $this->security->getUser()?->getUserIdentifier();
        if (null === $refusal || !$event->isMainRequest() || null === $principalId) {
            return;
        }

        $request = $event->getRequest();
        ReportTenantSwitch::cancel($request);
        $tenantId = self::tenantOf($refusal->url) ?? $this->context->current();
        $this->logger->notice('A service API refused the tenant {tenant} to the user; web returns to the landing page: {message}', [
            'tenant' => $tenantId?->toString(),
            'message' => $refusal->getMessage(),
        ]);
        if ($this->pages->opens($request, $tenantId)) {
            if (null !== $tenantId) {
                $this->lastUsed->forget($principalId, $tenantId);
            }
            $session = $request->hasSession() ? $request->getSession() : null;
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('warning', MyTenant::refusalOf(self::REFUSALS[$refusal->type()] ?? null));
            }
        }
        $event->setResponse(new RedirectResponse($this->urls->generate('home_landing'), Response::HTTP_SEE_OTHER));
    }

    private static function refusal(Throwable $exception): ?ApiProblemException
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof ApiProblemException && array_key_exists($current->type(), self::REFUSALS)) {
                return $current;
            }
        }

        return null;
    }

    /**
     * The tenant of a call of a tenant-scoped route of a service API, /v1/tenants/<tenant id>/…, or null.
     */
    private static function tenantOf(string $url): ?Ulid
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (1 !== preg_match('#/v1/tenants/([0-9A-HJKMNP-TV-Z]{26})(?:/|$)#', $path, $match) || !Ulid::isValid($match[1], Ulid::FORMAT_BASE_32)) {
            return null;
        }

        return Ulid::fromString($match[1]);
    }
}
