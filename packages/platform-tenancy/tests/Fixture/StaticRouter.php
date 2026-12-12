<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture;

use LogicException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * A router that only gives its routes, and counts how often it was asked for them.
 */
final class StaticRouter implements RouterInterface
{
    public int $loads = 0;

    public function __construct(
        private readonly RouteCollection $routes,
    ) {}

    public function getRouteCollection(): RouteCollection
    {
        ++$this->loads;

        return $this->routes;
    }

    public function setContext(RequestContext $context): void {}

    public function getContext(): RequestContext
    {
        return new RequestContext();
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        throw new LogicException('The static router generates no URL.');
    }

    /**
     * @return array<string, mixed>
     */
    public function match(string $pathinfo): array
    {
        throw new LogicException('The static router matches no path.');
    }
}
