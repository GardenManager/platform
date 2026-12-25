<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use Temporal\Interceptor\HeaderInterface;

/**
 * The tenant of a workflow, its ULID, in the header that the SDK passes on to its activities, its child workflows and
 * the run that continues it.
 */
final readonly class TenantHeader
{
    public const string NAME = 'tenant-id';

    public static function write(HeaderInterface $header, string $tenantId): HeaderInterface
    {
        return $header->withValue(self::NAME, $tenantId);
    }

    public static function read(HeaderInterface $header): ?string
    {
        $tenantId = $header->getValue(self::NAME, 'string');

        return is_string($tenantId) ? $tenantId : null;
    }
}
