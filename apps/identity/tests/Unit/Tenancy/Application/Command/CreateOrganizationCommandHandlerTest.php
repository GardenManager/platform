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
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(CreateOrganizationCommandHandler::class)]
final class CreateOrganizationCommandHandlerTest extends TestCase
{
    public function testCreatesAnOrganizationThatIsNotPersonalAndReportsIt(): void
    {
        $organizations = new InMemoryOrganizationRepository();
        $events = new RecordedTenancyEvents();
        $id = Organization::newId();

        new CreateOrganizationCommandHandler($organizations, new SignUpPolicy(true), self::createStub(CellBootstrapRepository::class), $events)(
            new CreateOrganizationCommand(Principal::user(Uuid::v4()), $id, ' Riverside Allotments ', true, new DateTimeImmutable('2026-12-21 09:00:00+00:00')),
        );

        $organization = $organizations->find($id);
        self::assertNotNull($organization);
        self::assertSame('Riverside Allotments', $organization->name());
        self::assertEquals(new DateTimeImmutable('2026-12-21 09:00:00+00:00'), $organization->createdAt());
        self::assertNull($organization->personalPrincipalId());
        self::assertSame([['organization.created', (string) $id]], $events->recorded());
    }

    public function testAnInviteOnlyCellCreatesNone(): void
    {
        $this->expectException(OrganizationCreationNotAllowed::class);

        new CreateOrganizationCommandHandler(new InMemoryOrganizationRepository(), new SignUpPolicy(false), self::createStub(CellBootstrapRepository::class), new RecordedTenancyEvents())(
            new CreateOrganizationCommand(Principal::user(Uuid::v4()), Organization::newId(), 'Riverside Allotments', true, new DateTimeImmutable()),
        );
    }

    public function testAnEmailThatIsNotVerifiedCreatesNone(): void
    {
        $this->expectException(EmailNotVerified::class);

        new CreateOrganizationCommandHandler(new InMemoryOrganizationRepository(), new SignUpPolicy(true), self::createStub(CellBootstrapRepository::class), new RecordedTenancyEvents())(
            new CreateOrganizationCommand(Principal::user(Uuid::v4()), Organization::newId(), 'Riverside Allotments', false, new DateTimeImmutable()),
        );
    }
}
