<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\Exception\EmailNotVerified;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationAdminNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationCreationNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationLastAdmin;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\SelfSignUpDisabled;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantLastOwner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(EmailNotVerified::class)]
#[CoversClass(OrganizationCreationNotAllowed::class)]
#[CoversClass(OrganizationNotFound::class)]
#[CoversClass(SelfSignUpDisabled::class)]
#[CoversClass(TenantLastOwner::class)]
#[CoversClass(MembershipNotFound::class)]
#[CoversClass(OrganizationLastAdmin::class)]
#[CoversClass(OrganizationAdminNotFound::class)]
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
            [['tenant-last-owner', 'Last owner of the tenant', 409], ['membership-not-found', 'Membership not found', 404]],
            array_map(
                static fn($problem): array => [$problem->type(), $problem->title(), $problem->status()],
                [TenantLastOwner::of($tenant, $tenant), MembershipNotFound::ofUser($tenant, $user)],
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
}
