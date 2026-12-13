<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Query;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Query\GetOrganizationQuery;
use GardenManager\Identity\Tenancy\Application\Query\GetOrganizationQueryHandler;
use GardenManager\Identity\Tenancy\Application\Query\GetPersonalOrganizationQuery;
use GardenManager\Identity\Tenancy\Application\Query\GetPersonalOrganizationQueryHandler;
use GardenManager\Identity\Tenancy\Application\View\OrganizationView;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationRepository;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(GetPersonalOrganizationQueryHandler::class)]
#[CoversClass(GetOrganizationQueryHandler::class)]
#[CoversClass(OrganizationView::class)]
final class GetPersonalOrganizationQueryHandlerTest extends TestCase
{
    public function testReadsThePersonalOrganizationOfThePrincipal(): void
    {
        $organizations = new InMemoryOrganizationRepository();
        $principalId = Uuid::v4();
        $now = new DateTimeImmutable('2026-12-13 09:00:00+00:00');
        $personal = Organization::personal(Organization::newId(), $principalId, 'Alice Example', $now);
        $organizations->add(Organization::create(Organization::newId(), 'Riverside Allotments', $now));
        $organizations->add($personal);

        $view = new GetPersonalOrganizationQueryHandler($organizations)(new GetPersonalOrganizationQuery(Principal::user($principalId)));

        self::assertEquals(new OrganizationView($personal->id(), 'Alice Example', true, $now), $view);
        self::assertEquals($view, new GetOrganizationQueryHandler($organizations)(new GetOrganizationQuery(Principal::user(Uuid::v4()), $personal->id())));
    }

    public function testAPrincipalWithoutOneGetsANotFoundProblem(): void
    {
        $this->expectException(OrganizationNotFound::class);

        new GetPersonalOrganizationQueryHandler(new InMemoryOrganizationRepository())(new GetPersonalOrganizationQuery(Principal::user(Uuid::v4())));
    }

    public function testAnUnknownOrganizationIsANotFoundProblem(): void
    {
        $this->expectException(OrganizationNotFound::class);

        new GetOrganizationQueryHandler(new InMemoryOrganizationRepository())(new GetOrganizationQuery(Principal::user(Uuid::v4()), Organization::newId()));
    }
}
