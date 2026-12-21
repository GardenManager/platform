<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Membership;

use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use GardenManager\Platform\Tenancy\Membership\TenantMembership;
use Symfony\Component\Uid\Ulid;

/**
 * The membership gate of platform-tenancy: admits a user who may view the tenant, as the PermissionChecker answers it,
 * an admin of its organization without a membership too, and no service, which holds no relation of a tenant.
 */
final readonly class CheckedTenantMembership implements TenantMembership
{
    public const string RELATION = 'can_view_tenant';
    public const string OBJECT_TYPE = 'tenant';

    public function __construct(
        private CurrentPrincipal $principal,
        private PermissionChecker $checker,
    ) {}

    public function admits(Ulid $tenantId): bool
    {
        $principal = $this->principal->get();

        return PrincipalType::User === $principal->type
            && $this->checker->isGranted($principal, self::RELATION, new ObjectReference(self::OBJECT_TYPE, $tenantId), false);
    }

    public function permission(): string
    {
        return self::RELATION;
    }
}
