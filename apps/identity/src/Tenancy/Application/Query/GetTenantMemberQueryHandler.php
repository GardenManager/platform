<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\EffectivePermissions;
use GardenManager\Identity\Tenancy\Application\TenantPermissions;
use GardenManager\Identity\Tenancy\Application\UserProfiles;
use GardenManager\Identity\Tenancy\Application\View\HeldRoleView;
use GardenManager\Identity\Tenancy\Application\View\MemberGroupView;
use GardenManager\Identity\Tenancy\Application\View\TenantMemberAccessView;
use GardenManager\Identity\Tenancy\Application\View\TenantMemberView;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\User\Application\View\UserProfileView;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetTenantMemberQueryHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private OrganizationAdminRepository $organizationAdmins,
        private GroupRepository $groups,
        private RoleAssignmentRepository $assignments,
        private UserProfiles $profiles,
        private TenantPermissions $permissions,
    ) {}

    public function __invoke(GetTenantMemberQuery $query): TenantMemberAccessView
    {
        $tenant = $this->tenants->find($query->tenantId) ?? throw TenantNotFound::tenant($query->tenantId);
        $membership = $this->memberships->ofUser($query->tenantId, $query->userId) ?? throw MembershipNotFound::ofUser($query->tenantId, $query->userId);
        $assignments = $this->assignments->reaching($query->tenantId, $query->userId);
        $organizationAdmin = null !== $this->organizationAdmins->ofUser($tenant->organizationId(), $query->userId);
        // Who is in a group shows to who manages the groups, and to who removes the member from them with the membership.
        $showsGroups = [] !== $this->permissions->held($query->principal, $query->tenantId, ['can_manage_members', 'can_manage_groups']);
        $profile = $this->profiles->of($query->principal, [$query->userId])[$query->userId->toRfc4122()] ?? null;

        return new TenantMemberAccessView(
            TenantMemberView::of($membership, $profile ?? new UserProfileView($query->userId, null, null)),
            $showsGroups ? array_map(MemberGroupView::of(...), $this->groups->ofUser($query->tenantId, $query->userId)) : null,
            array_map(HeldRoleView::of(...), $assignments),
            EffectivePermissions::of($membership, $organizationAdmin, $assignments),
        );
    }
}
