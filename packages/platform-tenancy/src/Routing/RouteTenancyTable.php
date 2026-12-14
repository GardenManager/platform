<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Routing;

use GardenManager\PHPStan\WorkerState;
use Symfony\Component\Config\ConfigCacheFactoryInterface;
use Symfony\Component\Config\ConfigCacheInterface;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Symfony\Component\Routing\RouterInterface;
use UnexpectedValueException;

/**
 * The tenancy of every route of the router by name, classified once and kept in the cache directory like the
 * matcher of the router; in debug mode a change of the routes builds it again.
 */
#[WorkerState(reason: 'The table contains only route declarations shared by every request.')]
final class RouteTenancyTable implements CacheWarmerInterface
{
    public const string FILE = 'platform_tenancy/route_tenancy.php';

    /**
     * @var array<string, array{string, string}>|null
     */
    private ?array $table = null;

    public function __construct(
        private readonly RouterInterface $router,
        private readonly RouteClassifier $classifier,
        private readonly ConfigCacheFactoryInterface $cacheFactory,
        private readonly string $cacheDir,
    ) {}

    public function tenancy(string $route): RouteTenancy
    {
        $this->table ??= $this->load($this->cacheDir);
        [$kind, $reason] = $this->table[$route] ?? [RouteKind::Unclassified->value, 'is no route of the router.'];

        return new RouteTenancy(RouteKind::from($kind), $reason);
    }

    public function isOptional(): bool
    {
        return true;
    }

    /**
     * @return list<string>
     */
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        $this->load($cacheDir);

        return [];
    }

    /**
     * @return array<string, array{string, string}>
     */
    private function load(string $cacheDir): array
    {
        $cache = $this->cacheFactory->cache($cacheDir . '/' . self::FILE, function (ConfigCacheInterface $cache): void {
            $routes = $this->router->getRouteCollection();
            $table = [];
            foreach ($routes->all() as $name => $route) {
                $tenancy = $this->classifier->classify($name, $route);
                $table[$name] = [$tenancy->kind->value, $tenancy->reason];
            }
            $cache->write('<?php return ' . var_export($table, true) . ";\n", $routes->getResources());
        });
        $table = require $cache->getPath();
        if (!is_array($table)) {
            throw new UnexpectedValueException(sprintf('%s holds no table of route tenancies.', $cache->getPath()));
        }

        /** @var array<string, array{string, string}> $table */
        return $table;
    }
}
