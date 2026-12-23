<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupsQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListRoleGroupCandidatesQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\Uid\Ulid;

/**
 * GET /v1/tenants/{tenantId}/groups: a page of the groups of the tenant of the URL, the first one or that of the cursor.
 * With withoutRole, it lists only those that the role is not assigned to, for who manages roles.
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
        $parameters = $operation->getParameters();
        $position = IdCursor::fromParameter(GroupsResource::LIST, $parameters?->get('cursor', QueryParameter::class));
        $role = $parameters?->get('withoutRole', QueryParameter::class)?->getValue();
        $principal = $this->principal->get();
        $tenantId = $this->tenant->tenantId();

        return GroupsResource::fromView($this->queries->ask(
            is_string($role)
                ? new ListRoleGroupCandidatesQuery($principal, $tenantId, Ulid::fromString($role), $position?->after, $position?->before)
                : new ListGroupsQuery($principal, $tenantId, $position?->after, $position?->before),
        ));
    }
}
