<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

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
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(CreateOrganizationCommandHandler::class)]
final class CreateOrganizationCommandHandlerTest extends TestCase
{
    public function testCreatesAnOrganizationThatIsNotPersonalAndReportsIt(): void
    {
        $organizations = new InMemoryOrganizationRepository();
        $events = new RecordedTenancyEvents();
        $id = Organization::newId();

        new CreateOrganizationCommandHandler($organizations, new SignUpPolicy(true), new MockClock(), self::createStub(CellBootstrapRepository::class), $events)(
            new CreateOrganizationCommand(Principal::user(Uuid::v4()), $id, ' Riverside Allotments ', true),
        );

        $organization = $organizations->find($id);
        self::assertNotNull($organization);
        self::assertSame('Riverside Allotments', $organization->name());
        self::assertNull($organization->personalPrincipalId());
        self::assertSame([['organization.created', (string) $id]], $events->recorded());
    }

    public function testAnInviteOnlyCellCreatesNone(): void
    {
        $this->expectException(OrganizationCreationNotAllowed::class);

        new CreateOrganizationCommandHandler(new InMemoryOrganizationRepository(), new SignUpPolicy(false), new MockClock(), self::createStub(CellBootstrapRepository::class), new RecordedTenancyEvents())(
            new CreateOrganizationCommand(Principal::user(Uuid::v4()), Organization::newId(), 'Riverside Allotments', true),
        );
    }

    public function testAnEmailThatIsNotVerifiedCreatesNone(): void
    {
        $this->expectException(EmailNotVerified::class);

        new CreateOrganizationCommandHandler(new InMemoryOrganizationRepository(), new SignUpPolicy(true), new MockClock(), self::createStub(CellBootstrapRepository::class), new RecordedTenancyEvents())(
            new CreateOrganizationCommand(Principal::user(Uuid::v4()), Organization::newId(), 'Riverside Allotments', false),
        );
    }
}
