<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\View\OrganizationView;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetPersonalOrganizationQueryHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
    ) {}

    public function __invoke(GetPersonalOrganizationQuery $query): OrganizationView
    {
        $principalId = PersonalPrincipal::idOf($query->principal);
        $organization = $this->organizations->findPersonal($principalId) ?? throw OrganizationNotFound::personalOf($principalId);

        return OrganizationView::of($organization);
    }
}
