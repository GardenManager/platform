<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Routing;

use GardenManager\Platform\Api\Audit\TenantPaths;
use InvalidArgumentException;

/**
 * The path under which a route is tenant-scoped, such as /v1/tenants/{tenantId}, whose last segment is the variable
 * that holds the tenant.
 */
final readonly class TenantRoutePrefix implements TenantPaths
{
    private const string PATTERN = '#^(?:/[A-Za-z0-9_.-]+)*/\{([A-Za-z_][A-Za-z0-9_]*)\}$#';

    public string $variable;

    public function __construct(
        public string $path,
    ) {
        if (1 !== preg_match(self::PATTERN, $path, $match)) {
            throw new InvalidArgumentException(sprintf('"%s" is no tenant route prefix such as /v1/tenants/{tenantId}: literal segments, then the variable of the tenant.', $path));
        }
        $this->variable = $match[1];
    }

    public static function isValid(string $path): bool
    {
        return 1 === preg_match(self::PATTERN, $path);
    }

    /**
     * Whether a route of this path is under the prefix.
     */
    public function covers(string $routePath): bool
    {
        return $routePath === $this->path || str_starts_with($routePath, $this->path . '/');
    }
}
