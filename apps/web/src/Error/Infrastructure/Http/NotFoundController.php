<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The last route, error_not_found of config/routes.yaml, for every URL that no other route matches. The firewall runs
 * before its 404, as it does not before a 404 of the router: a signed-in user sees the page in the app shell, and a
 * visitor signs in first, as on every page that is not public.
 */
#[AsController]
#[TenantLess(reason: 'A URL that no route matches names no tenant.')]
final readonly class NotFoundController
{
    public function __invoke(Request $request): never
    {
        throw new NotFoundHttpException(sprintf('No page at "%s %s".', $request->getMethod(), $request->getPathInfo()));
    }
}
