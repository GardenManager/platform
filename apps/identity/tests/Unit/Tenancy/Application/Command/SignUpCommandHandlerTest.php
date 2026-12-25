<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\SignUpCommand;
use GardenManager\Identity\Tenancy\Application\Command\SignUpCommandHandler;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\EmailNotVerified;
use GardenManager\Identity\Tenancy\Domain\Exception\SelfSignUpDisabled;
use GardenManager\Identity\Tenancy\Domain\Policy\SignUpPolicy;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationAdminRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenantProvisioning;
use GardenManager\Identity\Tests\Fixture\User\InMemoryUserRepository;
use GardenManager\Identity\Tests\Fixture\User\UserQueries;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(SignUpCommandHandler::class)]
#[CoversClass(PersonalPrincipal::class)]
final class SignUpCommandHandlerTest extends TestCase
{
    private const string NOW = '2026-12-13 09:00:00+00:00';

    private InMemoryOrganizationRepository $organizations;
    private InMemoryTenantRepository $tenants;
    private InMemoryUserRepository $users;
    private RecordedTenancyEvents $events;
    private RecordedTenancyAccess $access;
    private RecordedPermissionAudit $audit;
    private RecordedTenantProvisioning $provisioning;
    private InMemoryOrganizationAdminRepository $organizationAdmins;
    private Uuid $principalId;

    protected function setUp(): void
    {
        $this->organizations = new InMemoryOrganizationRepository();
        $this->tenants = new InMemoryTenantRepository();
        $this->users = new InMemoryUserRepository();
        $this->events = new RecordedTenancyEvents();
        $this->access = new RecordedTenancyAccess();
        $this->audit = new RecordedPermissionAudit();
        $this->provisioning = new RecordedTenantProvisioning();
        $this->organizationAdmins = new InMemoryOrganizationAdminRepository();
        $this->principalId = Uuid::v4();
        $this->users->provision($this->principalId, 'Alice Example', 'alice@example.com');
    }

    public function testCreatesThePersonalOrganizationAndItsTenantForTheFounderAndStartsItsProvisioning(): void
    {
        $command = $this->command(emailVerified: true);

        $this->handler(true)($command);

        $organization = $this->organizations->findPersonal($this->principalId);
        self::assertNotNull($organization);
        self::assertTrue($command->organizationId->equals($organization->id()));
        self::assertSame('Alice Example', $organization->name());
        self::assertEquals(new DateTimeImmutable(self::NOW), $organization->createdAt());
        $tenants = $this->tenants->all();
        self::assertCount(1, $tenants);
        self::assertTrue($command->tenantId->equals($tenants[0]->tenantId()));
        self::assertTrue($organization->id()->equals($tenants[0]->organizationId()));
        self::assertSame(['Alice Example', TenantStatus::Provisioning], [$tenants[0]->name(), $tenants[0]->status()]);
        self::assertTrue($this->principalId->equals($tenants[0]->founderId()));
        self::assertSame([['start', (string) $command->tenantId]], $this->provisioning->recorded());
    }

    public function testReportsTheOrganizationAndNoTenantYet(): void
    {
        $command = $this->command(emailVerified: true);

        $this->handler(true)($command);

        self::assertSame([['organization.created', (string) $command->organizationId]], $this->events->recorded());
    }

    public function testThePrincipalAdministersTheOrganizationOnceTheTransactionCommits(): void
    {
        $command = $this->command(emailVerified: true);

        $this->handler(true)($command);

        $admins = $this->organizationAdmins->ofOrganizationForShare($command->organizationId);
        self::assertCount(1, $admins);
        self::assertTrue($this->principalId->equals($admins[0]->userId()));
        $admin = sprintf('organization:%s#admin@user:%s', $command->organizationId, $this->principalId->toRfc4122());
        self::assertSame([$admin], $this->access->granted());
        self::assertSame([$admin], array_column($this->audit->recorded(), 1));
    }

    public function testAPrincipalWithoutAUserRecordSignsUpToNothing(): void
    {
        $this->users = new InMemoryUserRepository();

        try {
            $this->handler(true)($this->command(emailVerified: true));
            self::fail('A principal without a user record signed up.');
        } catch (UserNotFound) {
            self::assertSame([[], [], [], [], [], []], [$this->organizations->all(), $this->tenants->all(), $this->provisioning->recorded(), $this->events->recorded(), $this->access->granted(), $this->audit->recorded()]);
        }
    }

    public function testAPrincipalWithAPersonalOrganizationGetsNoOther(): void
    {
        $this->handler(true)($this->command(emailVerified: true));

        $this->handler(false)($this->command(emailVerified: false));

        self::assertCount(1, $this->organizations->all());
        self::assertCount(1, $this->tenants->all());
        self::assertCount(1, $this->provisioning->recorded());
        self::assertCount(1, $this->events->recorded());
        self::assertCount(1, $this->access->granted());
    }

    public function testAConcurrentSignUpThatStoredItsOrganizationFirstWins(): void
    {
        $winner = Organization::personal(Organization::newId(), $this->principalId, 'Alice Example', new DateTimeImmutable(self::NOW));
        $this->organizations->racedBy = $winner;

        $this->handler(true)($this->command(emailVerified: true));

        self::assertSame([$winner], $this->organizations->all());
        self::assertSame([[], [], [], [], []], [$this->tenants->all(), $this->provisioning->recorded(), $this->events->recorded(), $this->access->granted(), $this->audit->recorded()]);
    }

    public function testAnEmailThatIsNotVerifiedCreatesNothing(): void
    {
        try {
            $this->handler(true)($this->command(emailVerified: false));
            self::fail('The sign-up was not refused.');
        } catch (EmailNotVerified) {
            self::assertSame([[], [], [], [], [], []], [$this->organizations->all(), $this->tenants->all(), $this->provisioning->recorded(), $this->events->recorded(), $this->access->granted(), $this->audit->recorded()]);
        }
    }

    public function testAnInviteOnlyCellCreatesNothing(): void
    {
        $this->expectException(SelfSignUpDisabled::class);

        $this->handler(false)($this->command(emailVerified: true));
    }

    public function testAServiceHasNoPersonalOrganization(): void
    {
        $this->expectException(NotAUser::class);

        $this->handler(true)(new SignUpCommand(Principal::service('audit'), Organization::newId(), Tenant::newId(), 'Audit', true));
    }

    private function handler(bool $selfSignUp): SignUpCommandHandler
    {
        return new SignUpCommandHandler($this->organizations, $this->organizationAdmins, $this->tenants, UserQueries::of($this->users), new SignUpPolicy($selfSignUp), new MockClock(self::NOW), $this->events, $this->access, $this->audit, $this->provisioning);
    }

    private function command(bool $emailVerified): SignUpCommand
    {
        return new SignUpCommand(Principal::user($this->principalId), Organization::newId(), Tenant::newId(), ' Alice Example ', $emailVerified);
    }
}
