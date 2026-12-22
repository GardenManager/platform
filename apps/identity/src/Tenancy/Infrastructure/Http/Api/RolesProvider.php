<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListRolesQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/roles: a page of the roles of the tenant of the URL, the first one or that of the cursor.
 *
 * @implements ProviderInterface<RolesResource>
 */
final readonly class RolesProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): RolesResource
    {
        $position = IdCursor::fromParameter(RolesResource::LIST, $operation->getParameters()?->get('cursor', QueryParameter::class));

        return RolesResource::fromView($this->queries->ask(new ListRolesQuery($this->principal->get(), $this->tenant->tenantId(), $position?->after, $position?->before)));
    }
}
