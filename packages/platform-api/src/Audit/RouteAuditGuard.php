<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Audit;

use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Refuses every request of a route without an audit classification, which is a 500.
 */
final readonly class RouteAuditGuard
{
    /**
     * After the firewall, at 8, as TenantResolver.
     */
    public const int PRIORITY = 7;

    public function __construct(
        private RouteAuditTable $routes,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->routes->of($event->getRequest()->attributes->getString('_route'));
        }
    }
}
