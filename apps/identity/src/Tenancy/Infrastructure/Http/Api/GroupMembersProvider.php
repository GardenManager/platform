<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupMembersQuery;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/groups/{groupId}/members: a page of the members of the group, the first one or that of the
 * cursor.
 *
 * @implements ProviderInterface<GroupMembersResource>
 */
final readonly class GroupMembersProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GroupMembersResource
    {
        $position = IdCursor::fromParameter(GroupMembersResource::LIST, $operation->getParameters()?->get('cursor', QueryParameter::class));

        return GroupMembersResource::fromView($this->queries->ask(new ListGroupMembersQuery(
            $this->principal->get(),
            $this->tenant->tenantId(),
            UriVariables::ulid($uriVariables, 'groupId'),
            $position?->after,
            $position?->before,
        )));
    }
}
