<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupRolesQuery;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/groups/{groupId}/roles: the roles of the group.
 *
 * @implements ProviderInterface<GroupRolesResource>
 */
final readonly class GroupRolesProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GroupRolesResource
    {
        return GroupRolesResource::fromViews($this->queries->ask(new ListGroupRolesQuery($this->principal->get(), $this->tenant->tenantId(), UriVariables::ulid($uriVariables, 'groupId'))));
    }
}
