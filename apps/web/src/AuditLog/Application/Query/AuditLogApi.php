<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\AuditLog\Application\View\AuditEntries;
use GardenManager\Web\AuditLog\Application\View\AuditLogFilter;
use Symfony\Component\Uid\Ulid;

/**
 * The audit log of a tenant in audit, read with the access token of the signed-in user.
 */
interface AuditLogApi
{
    /**
     * GET /v1/tenants/{tenantId}/audit-entries: the first page of the entries that $filter lets through, newest first,
     * or the page of $cursor, which a page of the same filter gave.
     *
     * @throws ApiException
     */
    public function entries(Ulid $tenantId, AuditLogFilter $filter, ?string $cursor = null): AuditEntries;
}
