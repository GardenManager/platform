<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\GetGroupQuery;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/groups/{id}: a group of the tenant of the URL.
 *
 * @implements ProviderInterface<GroupResource>
 */
final readonly class GroupProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GroupResource
    {
        return GroupResource::fromView($this->queries->ask(new GetGroupQuery($this->principal->get(), $this->tenant->tenantId(), UriVariables::ulid($uriVariables, 'id'))));
    }
}
