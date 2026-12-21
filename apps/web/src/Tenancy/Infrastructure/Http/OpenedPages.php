<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Uid\Ulid;

/**
 * Whether a request opens a page of a tenant for the user: any request but a prefetch, and a prefetch from a page of
 * the same tenant, by its Referer, which the user has open. Turbo shows a prefetched page on a click without another
 * request.
 */
final readonly class OpenedPages
{
    public function __construct(
        private UrlMatcherInterface $router,
        private TenantRoutePrefix $prefix,
    ) {}

    public function opens(Request $request, ?Ulid $tenantId): bool
    {
        return !TurboRequest::isPrefetch($request) || (null !== $tenantId && (string) $tenantId === $this->refererTenant($request));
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
