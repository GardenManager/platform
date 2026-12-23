<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupsQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/groups: a page of the groups of the tenant of the URL, the first one or that of the cursor.
 *
 * @implements ProviderInterface<GroupsResource>
 */
final readonly class GroupsProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GroupsResource
    {
        $position = IdCursor::fromParameter(GroupsResource::LIST, $operation->getParameters()?->get('cursor', QueryParameter::class));

        return GroupsResource::fromView($this->queries->ask(new ListGroupsQuery($this->principal->get(), $this->tenant->tenantId(), $position?->after, $position?->before)));
    }
}
