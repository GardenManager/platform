<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Counts the main requests of the limited routes: those by address before the firewall, which may start a session or call
 * the provider, and those by principal right after it, before the body is read.
 */
final readonly class RequestLimits
{
    public const int BEFORE_FIREWALL = 10;
    /** The priority of TenantResolver too, so the bundle comes before PlatformTenancyBundle. */
    public const int AFTER_FIREWALL = 7;

    /**
     * @param array<string, RequestLimit> $routes by route name
     */
    public function __construct(
        private array $routes,
    ) {}

    public function beforeFirewall(RequestEvent $event): void
    {
        $this->count($event, LimitedBy::Address);
    }

    public function afterFirewall(RequestEvent $event): void
    {
        $this->count($event, LimitedBy::Principal);
    }

    private function count(RequestEvent $event, LimitedBy $by): void
    {
        $route = $event->getRequest()->attributes->get('_route');
        $limit = is_string($route) ? $this->routes[$route] ?? null : null;
        if ($event->isMainRequest() && $by === $limit?->by) {
            $limit->count($event->getRequest());
        }
    }
}
