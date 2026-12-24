<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\RevokeOrganizationAdminCommand;
use GardenManager\Identity\Tenancy\Application\Command\RevokeOrganizationAdminCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationAdminNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationLastAdmin;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tenancy\Domain\Policy\LastAdminPolicy;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationAdminRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[CoversClass(RevokeOrganizationAdminCommandHandler::class)]
#[CoversClass(LastAdminPolicy::class)]
final class RevokeOrganizationAdminCommandHandlerTest extends TestCase
{
    private InMemoryOrganizationRepository $organizations;
    private InMemoryOrganizationAdminRepository $admins;
    private RecordedTenancyEvents $events;
    private RecordedTenancyAccess $access;
    private RecordedPermissionAudit $audit;
    private Organization $organization;
    private OrganizationAdmin $first;
    private OrganizationAdmin $second;

    protected function setUp(): void
    {
        $this->organizations = new InMemoryOrganizationRepository();
        $this->admins = new InMemoryOrganizationAdminRepository();
        $this->events = new RecordedTenancyEvents();
        $this->access = new RecordedTenancyAccess();
        $this->audit = new RecordedPermissionAudit();
        $now = new DateTimeImmutable('2026-12-21 09:00:00+00:00');
        $this->organization = Organization::create(Organization::newId(), 'Riverside Allotments', $now);
        $this->organizations->add($this->organization);
        $this->first = OrganizationAdmin::first($this->organization, OrganizationAdmin::newId(), Uuid::v4(), $now);
        $this->second = OrganizationAdmin::granted($this->organization, OrganizationAdmin::newId(), Uuid::v4(), $now);
    }

    public function testRemovesTheAdminReportsItAndRevokesItsAccess(): void
    {
        $this->admins->add($this->first);
        $this->admins->add($this->second);

        $this->handler()(new RevokeOrganizationAdminCommand(Principal::user($this->first->userId()), $this->organization->id(), $this->second->userId()));

        self::assertSame([$this->first], $this->admins->all());
        self::assertSame([['organization-admin.revoked', (string) $this->second->id()]], $this->events->recorded());
        self::assertSame([['revoke', sprintf('organization:%s#admin@user:%s', $this->organization->id(), $this->second->userId()->toRfc4122())]], $this->audit->recorded());
        self::assertSame([sprintf('organization:%s#admin@user:%s', $this->organization->id(), $this->second->userId()->toRfc4122())], $this->access->revoked());
    }

    public function testTheLastAdminAUserWhoIsNoAdminAndAnUnknownOrganizationAreRefusedAndChangeNothing(): void
    {
        $this->admins->add($this->first);
        $refusals = [
            OrganizationLastAdmin::class => new RevokeOrganizationAdminCommand(Principal::user($this->first->userId()), $this->organization->id(), $this->first->userId()),
            OrganizationAdminNotFound::class => new RevokeOrganizationAdminCommand(Principal::user($this->first->userId()), $this->organization->id(), $this->second->userId()),
            OrganizationNotFound::class => new RevokeOrganizationAdminCommand(Principal::user($this->first->userId()), Organization::newId(), $this->first->userId()),
        ];
        foreach ($refusals as $refusal => $command) {
            try {
                $this->handler()($command);
                self::fail('The admin was revoked.');
            } catch (Throwable $exception) {
                self::assertInstanceOf($refusal, $exception);
            }
        }

        self::assertSame([$this->first], $this->admins->all());
        self::assertSame([[], [], []], [$this->events->recorded(), $this->access->revoked(), $this->audit->recorded()]);
    }

    public function testThePrincipalNeedsToManageTheAdminsOfTheOrganizationWithAnAnswerOfTheDatastore(): void
    {
        $attributes = new ReflectionClass(RevokeOrganizationAdminCommand::class)->getAttributes(RequiresPermission::class);

        self::assertCount(1, $attributes);
        $permission = $attributes[0]->newInstance();
        self::assertSame(['can_manage_admins', 'organizationId', true], [$permission->permission, $permission->objectProperty(), $permission->accessChange]);
    }

    private function handler(): RevokeOrganizationAdminCommandHandler
    {
        return new RevokeOrganizationAdminCommandHandler($this->organizations, $this->admins, new LastAdminPolicy($this->admins), $this->events, $this->access, $this->audit);
    }
}
