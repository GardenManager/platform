<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Audit;

use GardenManager\PHPStan\WorkerState;
use LogicException;
use Symfony\Component\Config\ConfigCacheFactoryInterface;
use Symfony\Component\Config\ConfigCacheInterface;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Symfony\Component\Routing\RouterInterface;
use UnexpectedValueException;

/**
 * The audit classification of every route of the router by name, classified once and kept in the cache directory like
 * the matcher of the router; in debug mode a change of the routes builds it again.
 */
#[WorkerState(reason: 'The table contains only route declarations shared by every request.')]
final class RouteAuditTable implements CacheWarmerInterface
{
    public const string FILE = 'platform_api/route_audit.php';

    /**
     * @var array<string, array{string, string|null, string|null, list<string>, string|null}|string>|null
     */
    private ?array $table = null;

    public function __construct(
        private readonly RouterInterface $router,
        private readonly RouteAuditClassifier $classifier,
        private readonly ConfigCacheFactoryInterface $cacheFactory,
        private readonly string $cacheDir,
    ) {}

    /**
     * @throws LogicException for a route without a fitting classification
     */
    public function of(string $route): RouteAudit
    {
        $this->table ??= $this->load($this->cacheDir);
        $entry = $this->table[$route] ?? 'is no route of the router.';
        if (is_string($entry)) {
            throw new LogicException(sprintf('The route "%s" %s', $route, $entry));
        }
        [$classification, $resource, $id, $filters, $reason] = $entry;

        return new RouteAudit(AuditClassification::from($classification), $resource, $id, $filters, $reason);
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
     * @return array<string, array{string, string|null, string|null, list<string>, string|null}|string>
     */
    private function load(string $cacheDir): array
    {
        $cache = $this->cacheFactory->cache($cacheDir . '/' . self::FILE, function (ConfigCacheInterface $cache): void {
            $routes = $this->router->getRouteCollection();
            $table = [];
            foreach ($routes->all() as $name => $route) {
                $audit = $this->classifier->classify($name, $route);
                $table[$name] = is_string($audit) ? $audit : [$audit->classification->value, $audit->resource, $audit->id, $audit->filters, $audit->reason];
            }
            $cache->write('<?php return ' . var_export($table, true) . ";\n", $routes->getResources());
        });

        $table = require $cache->getPath();
        if (!is_array($table)) {
            throw new UnexpectedValueException(sprintf('%s holds no table of audit classifications.', $cache->getPath()));
        }

        /** @var array<string, array{string, string|null, string|null, list<string>, string|null}|string> $table */
        return $table;
    }
}
