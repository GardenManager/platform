<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListRoleAssigneesQuery;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/roles/{roleId}/assignees: a page of the assignees of the role, the first one or that of the
 * cursor.
 *
 * @implements ProviderInterface<RoleAssigneesResource>
 */
final readonly class RoleAssigneesProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): RoleAssigneesResource
    {
        $position = IdCursor::fromParameter(RoleAssigneesResource::LIST, $operation->getParameters()?->get('cursor', QueryParameter::class));

        return RoleAssigneesResource::fromView($this->queries->ask(new ListRoleAssigneesQuery(
            $this->principal->get(),
            $this->tenant->tenantId(),
            UriVariables::ulid($uriVariables, 'roleId'),
            $position?->after,
            $position?->before,
        )));
    }
}
