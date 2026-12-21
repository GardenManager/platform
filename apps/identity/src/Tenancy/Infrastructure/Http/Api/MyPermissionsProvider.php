<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\GetMyPermissionsQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/me/permissions: the permissions that the principal holds on the tenant of the URL.
 *
 * @implements ProviderInterface<MyPermissionsResource>
 */
final readonly class MyPermissionsProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): MyPermissionsResource
    {
        return MyPermissionsResource::fromView($this->queries->ask(new GetMyPermissionsQuery($this->principal->get(), $this->tenant->tenantId())));
    }
}
