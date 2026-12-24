<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\CreateOrganizationCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateOrganizationCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Exception\EmailNotVerified;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationCreationNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Persistence\CellBootstrapRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\SignUpPolicy;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationAdminRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\User\InMemoryUserRepository;
use GardenManager\Identity\Tests\Fixture\User\UserQueries;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[CoversClass(CreateOrganizationCommandHandler::class)]
final class CreateOrganizationCommandHandlerTest extends TestCase
{
    private const string NOW = '2026-12-21 09:00:00+00:00';

    private InMemoryOrganizationRepository $organizations;
    private InMemoryOrganizationAdminRepository $admins;
    private InMemoryUserRepository $users;
    private RecordedTenancyEvents $events;
    private RecordedTenancyAccess $access;
    private RecordedPermissionAudit $audit;
    private Uuid $principalId;

    protected function setUp(): void
    {
        $this->organizations = new InMemoryOrganizationRepository();
        $this->admins = new InMemoryOrganizationAdminRepository();
        $this->users = new InMemoryUserRepository();
        $this->events = new RecordedTenancyEvents();
        $this->access = new RecordedTenancyAccess();
        $this->audit = new RecordedPermissionAudit();
        $this->principalId = Uuid::v4();
        $this->users->provision($this->principalId, 'Jo Example', 'jo@example.com');
    }

    public function testCreatesAnOrganizationThatIsNotPersonalAndReportsIt(): void
    {
        $id = Organization::newId();

        $this->handler(true)(new CreateOrganizationCommand(Principal::user($this->principalId), $id, ' Riverside Allotments ', true, new DateTimeImmutable(self::NOW)));

        $organization = $this->organizations->find($id);
        self::assertNotNull($organization);
        self::assertSame('Riverside Allotments', $organization->name());
        self::assertEquals(new DateTimeImmutable(self::NOW), $organization->createdAt());
        self::assertNull($organization->personalPrincipalId());
        self::assertSame([['organization.created', (string) $id]], $this->events->recorded());
    }

    public function testTheCreatorIsTheFirstAdminGrantedOnceTheTransactionCommits(): void
    {
        $id = Organization::newId();

        $this->handler(true)(new CreateOrganizationCommand(Principal::user($this->principalId), $id, 'Riverside Allotments', true, new DateTimeImmutable(self::NOW)));

        $admins = $this->admins->ofOrganizationForShare($id);
        self::assertCount(1, $admins);
        self::assertTrue($this->principalId->equals($admins[0]->userId()));
        self::assertEquals(new DateTimeImmutable(self::NOW), $admins[0]->createdAt());
        self::assertSame([sprintf('organization:%s#admin@user:%s', $id, $this->principalId->toRfc4122())], $this->access->granted());
        self::assertSame([['grant', sprintf('organization:%s#admin@user:%s', $id, $this->principalId->toRfc4122())]], $this->audit->recorded());
    }

    public function testAPrincipalWithoutAUserRecordCreatesNone(): void
    {
        $this->users = new InMemoryUserRepository();

        $failure = $this->failureOf(true, true);

        self::assertInstanceOf(UserNotFound::class, $failure);
        self::assertSame([[], [], [], []], [$this->organizations->all(), $this->events->recorded(), $this->access->granted(), $this->audit->recorded()]);
    }

    public function testAnInviteOnlyCellCreatesNone(): void
    {
        self::assertInstanceOf(OrganizationCreationNotAllowed::class, $this->failureOf(false, true));
        self::assertSame([[], []], [$this->organizations->all(), $this->access->granted()]);
    }

    public function testAnEmailThatIsNotVerifiedCreatesNone(): void
    {
        self::assertInstanceOf(EmailNotVerified::class, $this->failureOf(true, false));
        self::assertSame([[], []], [$this->organizations->all(), $this->access->granted()]);
    }

    private function failureOf(bool $selfSignUp, bool $emailVerified): ?Throwable
    {
        try {
            $this->handler($selfSignUp)(new CreateOrganizationCommand(Principal::user($this->principalId), Organization::newId(), 'Riverside Allotments', $emailVerified, new DateTimeImmutable(self::NOW)));
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    }

    private function handler(bool $selfSignUp): CreateOrganizationCommandHandler
    {
        return new CreateOrganizationCommandHandler(
            $this->organizations,
            $this->admins,
            new SignUpPolicy($selfSignUp),
            self::createStub(CellBootstrapRepository::class),
            UserQueries::of($this->users),
            $this->events,
            $this->access,
            $this->audit,
        );
    }
}
