<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

/**
 * The principal of the request is no member of the tenant of its URL: never was, is no longer, or the tenant does not
 * exist, each with the same problem.
 */
final class TenantAccessRevoked extends ProblemException
{
    private function __construct(
        public readonly Ulid $tenantId,
    ) {
        parent::__construct('You are no member of this tenant.', ['tenant_id' => $tenantId->toString()]);
    }

    public static function tenant(Ulid $tenantId): self
    {
        return new self($tenantId);
    }

    public function type(): string
    {
        return 'tenant-access-revoked';
    }

    public function title(): string
    {
        return 'Tenant access revoked';
    }

    public function status(): int
    {
        return 403;
    }
}
