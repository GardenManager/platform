<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\OrganizationView;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetOrganizationQueryHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
    ) {}

    public function __invoke(GetOrganizationQuery $query): OrganizationView
    {
        return OrganizationView::of($this->organizations->find($query->organizationId) ?? throw OrganizationNotFound::withId($query->organizationId));
    }
}
