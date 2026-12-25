<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipEnd;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * The facts of the Tenancy module in the outbox of identity, on the topic identity.events.v1. An organization belongs
 * to no tenant, so its creation and the grants and revocations of its admins are facts of the cell, as the grant of its operator is; the creation of a
 * tenant, of its owner membership and of its default roles happens outside any tenant and names that tenant.
 */
final readonly class OutboxTenancyEvents implements TenancyEvents
{
    public const string ORGANIZATION_CREATED = 'identity.organization.created.v1';
    public const string ORGANIZATION_DELETED = 'identity.organization.deleted.v1';
    public const string TENANT_CREATED = 'identity.tenant.created.v1';
    public const string TENANT_SUSPENDED = 'identity.tenant.suspended.v1';
    public const string TENANT_RESUMED = 'identity.tenant.resumed.v1';
    public const string TENANT_DELETED = 'identity.tenant.deleted.v1';
    public const string MEMBERSHIP_CREATED = 'identity.membership.created.v1';
    public const string MEMBERSHIP_CHANGED = 'identity.membership.changed.v1';
    public const string MEMBERSHIP_REVOKED = 'identity.membership.revoked.v1';
    public const string ORGANIZATION_ADMIN_GRANTED = 'identity.organization-admin.granted.v1';
    public const string ORGANIZATION_ADMIN_REVOKED = 'identity.organization-admin.revoked.v1';
    public const string CELL_OPERATOR_GRANTED = 'identity.cell-operator.granted.v1';
    public const string ROLE_CREATED = 'identity.role.created.v1';
    public const string ROLE_CHANGED = 'identity.role.changed.v1';
    public const string ROLE_DELETED = 'identity.role.deleted.v1';
    public const string GROUP_CREATED = 'identity.group.created.v1';
    public const string GROUP_CHANGED = 'identity.group.changed.v1';
    public const string GROUP_DELETED = 'identity.group.deleted.v1';
    public const string GROUP_MEMBER_ADDED = 'identity.group.member-added.v1';
    public const string GROUP_MEMBER_REMOVED = 'identity.group.member-removed.v1';
    public const string ROLE_ASSIGNMENT_CREATED = 'identity.role-assignment.created.v1';
    public const string ROLE_ASSIGNMENT_DELETED = 'identity.role-assignment.deleted.v1';
    public const string INVITATION_CREATED = 'identity.invitation.created.v1';
    public const string INVITATION_RESENT = 'identity.invitation.resent.v1';
    public const string INVITATION_REVOKED = 'identity.invitation.revoked.v1';
    public const string INVITATION_ACCEPTED = 'identity.invitation.accepted.v1';

    /**
     * The version of an aggregate its creation gives it.
     */
    private const int CREATED = 1;

    /**
     * The version that its removal gives an organization, one of its admins or the assignment of a role, which never change.
     */
    private const int REVOKED = 2;

    public function __construct(private OutboxEmitter $outbox) {}

    public function organizationCreated(Organization $organization): void
    {
        $this->outbox->emitWithoutTenant(self::ORGANIZATION_CREATED, $organization->id(), self::CREATED, [
            'personal' => null !== $organization->personalPrincipalId(),
        ]);
    }

    public function organizationDeleted(Organization $organization): void
    {
        $this->outbox->emitWithoutTenant(self::ORGANIZATION_DELETED, $organization->id(), self::REVOKED, []);
    }

    public function tenantCreated(Tenant $tenant): void
    {
        $this->outbox->emitIn($tenant->tenantId(), self::TENANT_CREATED, $tenant->tenantId(), self::CREATED, [
            'organizationId' => $tenant->organizationId()->toBase32(),
            'status' => $tenant->status()->value,
        ]);
    }

    public function tenantSuspended(Tenant $tenant): void
    {
        $this->outbox->emitIn($tenant->tenantId(), self::TENANT_SUSPENDED, $tenant->tenantId(), $tenant->version(), []);
    }

    public function tenantResumed(Tenant $tenant): void
    {
        $this->outbox->emitIn($tenant->tenantId(), self::TENANT_RESUMED, $tenant->tenantId(), $tenant->version(), []);
    }

    public function tenantDeleted(Tenant $tenant): void
    {
        $this->outbox->emitIn($tenant->tenantId(), self::TENANT_DELETED, $tenant->tenantId(), $tenant->version(), [
            'organizationId' => $tenant->organizationId()->toBase32(),
        ]);
    }

    public function membershipCreated(Membership $membership): void
    {
        $this->outbox->emitIn($membership->tenantId(), self::MEMBERSHIP_CREATED, $membership->id(), $membership->version(), self::ofMembership($membership));
    }

    public function membershipChanged(Membership $membership): void
    {
        $this->outbox->emitIn($membership->tenantId(), self::MEMBERSHIP_CHANGED, $membership->id(), $membership->version(), self::ofMembership($membership));
    }

    public function membershipRevoked(Membership $membership, MembershipEnd $end): void
    {
        $this->outbox->emitIn($membership->tenantId(), self::MEMBERSHIP_REVOKED, $membership->id(), $membership->version() + 1, [
            ...self::ofMembership($membership),
            'reason' => $end->value,
        ]);
    }

    public function organizationAdminGranted(OrganizationAdmin $admin): void
    {
        $this->outbox->emitWithoutTenant(self::ORGANIZATION_ADMIN_GRANTED, $admin->id(), self::CREATED, self::ofAdmin($admin));
    }

    public function organizationAdminRevoked(OrganizationAdmin $admin): void
    {
        $this->outbox->emitWithoutTenant(self::ORGANIZATION_ADMIN_REVOKED, $admin->id(), self::REVOKED, self::ofAdmin($admin));
    }

    public function cellOperatorGranted(CellBootstrap $cell): void
    {
        $operator = $cell->operatorId() ?? throw new LogicException('The cell has no operator.');
        $this->outbox->emitWithoutTenant(self::CELL_OPERATOR_GRANTED, $cell->id(), self::CREATED, [
            'cellId' => $cell->cellNamespace()->toRfc4122(),
            'userId' => $operator->toRfc4122(),
        ]);
    }

    public function roleCreated(Role $role): void
    {
        $this->outbox->emitIn($role->tenantId(), self::ROLE_CREATED, $role->id(), $role->version(), self::ofRole($role));
    }

    public function roleChanged(Role $role): void
    {
        $this->outbox->emitIn($role->tenantId(), self::ROLE_CHANGED, $role->id(), $role->version(), self::ofRole($role));
    }

    public function roleDeleted(Role $role): void
    {
        $this->outbox->emitIn($role->tenantId(), self::ROLE_DELETED, $role->id(), $role->version() + 1, self::ofRole($role));
    }

    public function groupCreated(Group $group): void
    {
        $this->outbox->emitIn($group->tenantId(), self::GROUP_CREATED, $group->id(), $group->version(), []);
    }

    public function groupChanged(Group $group): void
    {
        $this->outbox->emitIn($group->tenantId(), self::GROUP_CHANGED, $group->id(), $group->version(), []);
    }

    public function groupDeleted(Group $group): void
    {
        $this->outbox->emitIn($group->tenantId(), self::GROUP_DELETED, $group->id(), $group->version() + 1, []);
    }

    public function groupMemberAdded(GroupMember $member): void
    {
        $this->outbox->emitIn($member->tenantId(), self::GROUP_MEMBER_ADDED, $member->group()->id(), $member->group()->version(), self::ofGroupMember($member));
    }

    public function groupMemberRemoved(GroupMember $member): void
    {
        $this->outbox->emitIn($member->tenantId(), self::GROUP_MEMBER_REMOVED, $member->group()->id(), $member->group()->version(), self::ofGroupMember($member));
    }

    public function roleAssigned(RoleAssignment $assignment): void
    {
        $this->outbox->emitIn($assignment->tenantId(), self::ROLE_ASSIGNMENT_CREATED, $assignment->id(), self::CREATED, self::ofAssignment($assignment));
    }

    public function roleUnassigned(RoleAssignment $assignment): void
    {
        $this->outbox->emitIn($assignment->tenantId(), self::ROLE_ASSIGNMENT_DELETED, $assignment->id(), self::REVOKED, self::ofAssignment($assignment));
    }

    public function invitationCreated(Invitation $invitation): void
    {
        $this->outbox->emitIn($invitation->tenantId(), self::INVITATION_CREATED, $invitation->id(), $invitation->version(), self::ofOpen($invitation));
    }

    public function invitationResent(Invitation $invitation): void
    {
        $this->outbox->emitIn($invitation->tenantId(), self::INVITATION_RESENT, $invitation->id(), $invitation->version(), self::ofOpen($invitation));
    }

    public function invitationRevoked(Invitation $invitation): void
    {
        $this->outbox->emitIn($invitation->tenantId(), self::INVITATION_REVOKED, $invitation->id(), $invitation->version(), [
            'inviterId' => $invitation->inviterId()->toRfc4122(),
        ]);
    }

    public function invitationAccepted(Invitation $invitation, Membership $membership): void
    {
        $this->outbox->emitIn($invitation->tenantId(), self::INVITATION_ACCEPTED, $invitation->id(), $invitation->version(), [
            'inviterId' => $invitation->inviterId()->toRfc4122(),
            'membershipId' => $membership->id()->toBase32(),
        ]);
    }

    /**
     * @return array{userId: string, role: string}
     */
    private static function ofMembership(Membership $membership): array
    {
        return [
            'userId' => $membership->userId()->toRfc4122(),
            'role' => $membership->role()->value,
        ];
    }

    /**
     * @return array{inviterId: string, expiresAt: string}
     */
    private static function ofOpen(Invitation $invitation): array
    {
        return [
            'inviterId' => $invitation->inviterId()->toRfc4122(),
            'expiresAt' => $invitation->expiresAt()->format(DATE_RFC3339),
        ];
    }

    /**
     * @return array{userId: string}
     */
    private static function ofGroupMember(GroupMember $member): array
    {
        return ['userId' => $member->userId()->toRfc4122()];
    }

    /**
     * @return array{permissions: list<string>}
     */
    private static function ofRole(Role $role): array
    {
        return ['permissions' => array_column($role->permissions(), 'value')];
    }

    /**
     * @return array{roleId: string, userId: string}|array{roleId: string, groupId: string}
     */
    private static function ofAssignment(RoleAssignment $assignment): array
    {
        $assignee = $assignment->assignee();
        $roleId = $assignment->role()->id()->toBase32();

        return $assignee instanceof Ulid ? ['roleId' => $roleId, 'groupId' => $assignee->toBase32()] : ['roleId' => $roleId, 'userId' => $assignee->toRfc4122()];
    }

    /**
     * @return array{organizationId: string, userId: string}
     */
    private static function ofAdmin(OrganizationAdmin $admin): array
    {
        return [
            'organizationId' => $admin->organizationId()->toBase32(),
            'userId' => $admin->userId()->toRfc4122(),
        ];
    }
}
