<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\GrantOrganizationAdminCommand;
use GardenManager\Identity\Tenancy\Application\Command\GrantOrganizationAdminCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationAdminRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\User\InMemoryUserRepository;
use GardenManager\Identity\Tests\Fixture\User\UserQueries;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[CoversClass(GrantOrganizationAdminCommandHandler::class)]
final class GrantOrganizationAdminCommandHandlerTest extends TestCase
{
    private const string NOW = '2026-12-21 09:00:00+00:00';

    private InMemoryOrganizationRepository $organizations;
    private InMemoryOrganizationAdminRepository $admins;
    private InMemoryUserRepository $users;
    private RecordedTenancyEvents $events;
    private RecordedTenancyAccess $access;
    private RecordedPermissionAudit $audit;
    private Organization $organization;
    private Principal $admin;
    private Uuid $userId;

    protected function setUp(): void
    {
        $this->organizations = new InMemoryOrganizationRepository();
        $this->admins = new InMemoryOrganizationAdminRepository();
        $this->users = new InMemoryUserRepository();
        $this->events = new RecordedTenancyEvents();
        $this->access = new RecordedTenancyAccess();
        $this->audit = new RecordedPermissionAudit();
        $now = new DateTimeImmutable(self::NOW);
        $this->organization = Organization::create(Organization::newId(), 'Riverside Allotments', $now);
        $this->organizations->add($this->organization);
        $adminId = Uuid::v4();
        $this->admins->add(OrganizationAdmin::first($this->organization, OrganizationAdmin::newId(), $adminId, $now));
        $this->admin = Principal::user($adminId);
        $this->userId = Uuid::v4();
        $this->users->provision($this->userId, 'Kim Example', null);
    }

    public function testAddsTheAdminReportsItAndGrantsItAfterTheCommit(): void
    {
        $this->handler()(new GrantOrganizationAdminCommand($this->admin, $this->organization->id(), $this->userId));

        $added = $this->admins->all()[1] ?? self::fail('No admin was added.');
        self::assertTrue($this->userId->equals($added->userId()));
        self::assertEquals(new DateTimeImmutable(self::NOW), $added->createdAt());
        self::assertSame([['organization-admin.granted', (string) $added->id()]], $this->events->recorded());
        self::assertSame([sprintf('organization:%s#admin@user:%s', $this->organization->id(), $this->userId->toRfc4122())], $this->access->granted());
        self::assertSame([['grant', sprintf('organization:%s#admin@user:%s', $this->organization->id(), $this->userId->toRfc4122())]], $this->audit->recorded());
    }

    public function testAUserWhoIsAnAdminAlreadyChangesNoRowAndReportsNothingButHasTheAccessWrittenAgain(): void
    {
        $this->handler()(new GrantOrganizationAdminCommand($this->admin, $this->organization->id(), $this->userId));
        $this->handler()(new GrantOrganizationAdminCommand($this->admin, $this->organization->id(), $this->userId));

        self::assertCount(2, $this->admins->all());
        self::assertCount(1, $this->events->recorded());
        $tuple = sprintf('organization:%s#admin@user:%s', $this->organization->id(), $this->userId->toRfc4122());
        self::assertSame([$tuple, $tuple], $this->access->granted());
    }

    public function testAnUnknownOrganizationOrAUserWithoutARecordGetsNoAdmin(): void
    {
        $refusals = [
            OrganizationNotFound::class => new GrantOrganizationAdminCommand($this->admin, Organization::newId(), $this->userId),
            UserNotFound::class => new GrantOrganizationAdminCommand($this->admin, $this->organization->id(), Uuid::v4()),
        ];
        foreach ($refusals as $refusal => $command) {
            try {
                $this->handler()($command);
                self::fail('The admin was added.');
            } catch (Throwable $exception) {
                self::assertInstanceOf($refusal, $exception);
            }
        }

        self::assertCount(1, $this->admins->all());
        self::assertSame([[], [], []], [$this->events->recorded(), $this->access->granted(), $this->audit->recorded()]);
    }

    public function testThePrincipalNeedsToManageTheAdminsOfTheOrganizationWithAnAnswerOfTheDatastore(): void
    {
        $attributes = new ReflectionClass(GrantOrganizationAdminCommand::class)->getAttributes(RequiresPermission::class);

        self::assertCount(1, $attributes);
        $permission = $attributes[0]->newInstance();
        self::assertSame(['can_manage_admins', 'organizationId', true], [$permission->permission, $permission->objectProperty(), $permission->accessChange]);
    }

    private function handler(): GrantOrganizationAdminCommandHandler
    {
        return new GrantOrganizationAdminCommandHandler($this->organizations, $this->admins, UserQueries::of($this->users), new MockClock(self::NOW), $this->events, $this->access, $this->audit);
    }
}
