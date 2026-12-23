<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\AlreadyMember;
use GardenManager\Identity\Tenancy\Domain\Exception\AlreadyOwner;
use GardenManager\Identity\Tenancy\Domain\Exception\EmailNotVerified;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupFull;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupInUse;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupMemberNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNameTaken;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationAlreadyOpen;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationClosed;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationAdminNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationCreationNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationLastAdmin;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\OwnerRemovalNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\OwnershipChangeNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleAssignmentNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleFull;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleInUse;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleLocked;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNameTaken;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\SelfSignUpDisabled;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantLastOwner;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantOwnerNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantOwnersFull;
use GardenManager\Identity\Tenancy\Domain\ValueObject\RoleAssignees;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(GroupFull::class)]
#[CoversClass(GroupInUse::class)]
#[CoversClass(GroupMemberNotFound::class)]
#[CoversClass(GroupNameTaken::class)]
#[CoversClass(GroupNotFound::class)]
#[CoversClass(AlreadyMember::class)]
#[CoversClass(EmailNotVerified::class)]
#[CoversClass(OrganizationCreationNotAllowed::class)]
#[CoversClass(OrganizationNotFound::class)]
#[CoversClass(SelfSignUpDisabled::class)]
#[CoversClass(TenantLastOwner::class)]
#[CoversClass(OwnerRemovalNotAllowed::class)]
#[CoversClass(AlreadyOwner::class)]
#[CoversClass(OwnershipChangeNotAllowed::class)]
#[CoversClass(TenantOwnerNotFound::class)]
#[CoversClass(TenantOwnersFull::class)]
#[CoversClass(MembershipNotFound::class)]
#[CoversClass(OrganizationLastAdmin::class)]
#[CoversClass(OrganizationAdminNotFound::class)]
#[CoversClass(RoleNotFound::class)]
#[CoversClass(RoleLocked::class)]
#[CoversClass(RoleNameTaken::class)]
#[CoversClass(RoleInUse::class)]
#[CoversClass(RoleFull::class)]
#[CoversClass(RoleAssignmentNotFound::class)]
#[CoversClass(InvitationNotFound::class)]
#[CoversClass(InvitationAlreadyOpen::class)]
#[CoversClass(InvitationClosed::class)]
final class ProblemTypesTest extends TestCase
{
    public function testTheRefusalsOfTheSignUpPolicyAreForbidden(): void
    {
        self::assertSame(
            [
                ['email-not-verified', 'Email not verified', 403],
                ['organization-creation-not-allowed', 'Organization creation not allowed', 403],
                ['self-signup-disabled', 'Self sign-up disabled', 403],
            ],
            array_map(
                static fn($problem): array => [$problem->type(), $problem->title(), $problem->status()],
                [EmailNotVerified::forSignUp(), OrganizationCreationNotAllowed::inviteOnly(), SelfSignUpDisabled::inviteOnly()],
            ),
        );
    }

    public function testAnEmailThatIsNotVerifiedNamesWhatItRefuses(): void
    {
        self::assertStringStartsWith('Signing up needs', EmailNotVerified::forSignUp()->getMessage());
        self::assertStringStartsWith('Creating an organization needs', EmailNotVerified::forOrganization()->getMessage());
    }

    public function testAMissingOrganizationIsA404(): void
    {
        $id = Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AB');
        $problem = OrganizationNotFound::withId($id);

        self::assertSame(['organization-not-found', 'Organization not found', 404], [$problem->type(), $problem->title(), $problem->status()]);
        self::assertSame('Organization 01KCF8Y6K2V4N9R7T5W3X1Z0AB does not exist.', $problem->getMessage());
        self::assertSame(['organization_id' => '01KCF8Y6K2V4N9R7T5W3X1Z0AB'], $problem->context());
    }

    public function testAMissingPersonalOrganizationNamesTheSignUp(): void
    {
        $problem = OrganizationNotFound::personalOf(Uuid::fromString('cec7633c-828d-5577-8a4a-bbc0cc5aacfe'));

        self::assertSame('Principal cec7633c-828d-5577-8a4a-bbc0cc5aacfe has no personal organization; POST /v1/me/sign-up creates it.', $problem->getMessage());
    }

    public function testTheLastOwnerIsAConflictAndAMissingMembershipIsNotFound(): void
    {
        $tenant = Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AB');
        $user = Uuid::fromString('cec7633c-828d-5577-8a4a-bbc0cc5aacfe');

        self::assertSame(
            [['tenant-last-owner', 'Last owner of the tenant', 409], ['membership-not-found', 'Membership not found', 404], ['already-member', 'Already a member', 409], ['owner-removal-not-allowed', 'Owner removal not allowed', 403], ['ownership-change-not-allowed', 'Ownership change not allowed', 403], ['tenant-owner-not-found', 'Tenant owner not found', 404], ['already-owner', 'Already an owner', 409], ['tenant-owners-full', 'Tenant owners full', 409]],
            array_map(
                static fn($problem): array => [$problem->type(), $problem->title(), $problem->status()],
                [TenantLastOwner::of($tenant, $tenant), MembershipNotFound::ofUser($tenant, $user), AlreadyMember::of($tenant, $user), OwnerRemovalNotAllowed::by($user, $tenant, $user), OwnershipChangeNotAllowed::by($user, $tenant), TenantOwnerNotFound::of($tenant, $user), AlreadyOwner::of($tenant, $user), TenantOwnersFull::of($tenant)],
            ),
        );
        self::assertSame(['tenant_id' => '01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'user_id' => 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe'], MembershipNotFound::ofUser($tenant, $user)->context());
    }

    public function testTheLastAdminIsAConflictAndAMissingAdminIsNotFound(): void
    {
        $organization = Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AB');
        $user = Uuid::fromString('cec7633c-828d-5577-8a4a-bbc0cc5aacfe');

        self::assertSame(
            [['organization-last-admin', 'Last admin of the organization', 409], ['organization-admin-not-found', 'Organization admin not found', 404]],
            array_map(
                static fn($problem): array => [$problem->type(), $problem->title(), $problem->status()],
                [OrganizationLastAdmin::of($organization, $user), OrganizationAdminNotFound::of($organization, $user)],
            ),
        );
        self::assertSame(['organization_id' => '01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'user_id' => 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe'], OrganizationLastAdmin::of($organization, $user)->context());
    }

    public function testTheProblemsOfARoleNameItItsTenantAndWhatRefusedTheRequest(): void
    {
        $tenant = Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AB');
        $role = Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AD');

        self::assertSame(
            [
                ['role-not-found', 'Role not found', 404, 'Role 01KCF8Y6K2V4N9R7T5W3X1Z0AD does not exist in tenant 01KCF8Y6K2V4N9R7T5W3X1Z0AB.'],
                ['role-locked', 'Default role', 409, 'Role 01KCF8Y6K2V4N9R7T5W3X1Z0AD is the default role auditor of the tenant, which can be neither changed nor deleted.'],
                ['role-name-taken', 'Role name taken', 409, 'Another role of the tenant is named "Volunteers".'],
                ['role-in-use', 'Role in use', 409, 'Role 01KCF8Y6K2V4N9R7T5W3X1Z0AD is assigned to 3 user(s) and 1 group(s), who would lose its permissions; confirm=true deletes it with its assignments.'],
                ['role-full', 'Role full', 409, 'Role 01KCF8Y6K2V4N9R7T5W3X1Z0AD is assigned to 1000 members and groups, the most a role takes; assign it to a group and add members to that.'],
                ['role-assignment-not-found', 'Role assignment not found', 404, 'Role 01KCF8Y6K2V4N9R7T5W3X1Z0AD is not assigned to user cec7633c-828d-5577-8a4a-bbc0cc5aacfe.'],
                ['role-assignment-not-found', 'Role assignment not found', 404, 'Role 01KCF8Y6K2V4N9R7T5W3X1Z0AD is not assigned to group 01KCF8Y6K2V4N9R7T5W3X1Z0AE.'],
            ],
            array_map(
                static fn($problem): array => [$problem->type(), $problem->title(), $problem->status(), $problem->getMessage()],
                [RoleNotFound::withId($tenant, $role), RoleLocked::of($tenant, $role, DefaultRole::Auditor), RoleNameTaken::of($tenant, 'Volunteers'), RoleInUse::by($tenant, $role, new RoleAssignees(3, 1)), RoleFull::of($tenant, $role), RoleAssignmentNotFound::toUser($tenant, $role, Uuid::fromString('cec7633c-828d-5577-8a4a-bbc0cc5aacfe')), RoleAssignmentNotFound::toGroup($tenant, $role, Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AE'))],
            ),
        );
        self::assertSame(['tenant_id' => (string) $tenant, 'role_id' => (string) $role, 'users' => 3, 'groups' => 1], RoleInUse::by($tenant, $role, new RoleAssignees(3, 1))->context());
    }

    public function testTheProblemsOfAGroupNameItItsTenantAndWhatRefusedTheRequest(): void
    {
        $tenant = Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AB');
        $group = Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AD');
        $user = Uuid::fromString('cec7633c-828d-5577-8a4a-bbc0cc5aacfe');

        self::assertSame(
            [
                ['group-not-found', 'Group not found', 404, 'Group 01KCF8Y6K2V4N9R7T5W3X1Z0AD does not exist in tenant 01KCF8Y6K2V4N9R7T5W3X1Z0AB.'],
                ['group-name-taken', 'Group name taken', 409, 'Another group of the tenant is named "Pruners".'],
                ['group-in-use', 'Group in use', 409, 'Group 01KCF8Y6K2V4N9R7T5W3X1Z0AD has 3 member(s) and holds 2 role(s); confirm=true deletes it with its memberships and the assignments of its roles.'],
                ['group-full', 'Group full', 409, 'Group 01KCF8Y6K2V4N9R7T5W3X1Z0AD has 1000 members, the most a group takes in.'],
                ['group-member-not-found', 'Group member not found', 404, 'User cec7633c-828d-5577-8a4a-bbc0cc5aacfe is not in group 01KCF8Y6K2V4N9R7T5W3X1Z0AD.'],
            ],
            array_map(
                static fn($problem): array => [$problem->type(), $problem->title(), $problem->status(), $problem->getMessage()],
                [GroupNotFound::withId($tenant, $group), GroupNameTaken::of($tenant, 'Pruners'), GroupInUse::by($tenant, $group, 3, 2), GroupFull::of($tenant, $group), GroupMemberNotFound::ofUser($tenant, $group, $user)],
            ),
        );
        self::assertSame(['tenant_id' => (string) $tenant, 'group_id' => (string) $group, 'members' => 3, 'roles' => 2], GroupInUse::by($tenant, $group, 3, 2)->context());
    }

    public function testTheProblemsOfAnInvitationNameItAndNeverItsAddress(): void
    {
        $tenant = Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AB');
        $invitation = Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AD');

        self::assertSame(
            [
                ['invitation-not-found', 'Invitation not found', 404, 'Invitation 01KCF8Y6K2V4N9R7T5W3X1Z0AD does not exist in tenant 01KCF8Y6K2V4N9R7T5W3X1Z0AB.'],
                ['invitation-already-open', 'Invitation already open', 409, 'The tenant has the open invitation 01KCF8Y6K2V4N9R7T5W3X1Z0AD for this address; send that one again or revoke it.'],
                ['invitation-closed', 'Invitation closed', 409, 'Invitation 01KCF8Y6K2V4N9R7T5W3X1Z0AD was accepted already.'],
            ],
            array_map(
                static fn($problem): array => [$problem->type(), $problem->title(), $problem->status(), $problem->getMessage()],
                [InvitationNotFound::withId($tenant, $invitation), InvitationAlreadyOpen::of($tenant, $invitation), InvitationClosed::of($tenant, $invitation, InvitationStatus::Accepted)],
            ),
        );
    }
}
