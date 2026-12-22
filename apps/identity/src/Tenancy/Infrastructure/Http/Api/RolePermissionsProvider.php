<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListRolePermissionsQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;

/**
 * GET /v1/permissions: the catalog of the permissions that a role may hold.
 *
 * @implements ProviderInterface<RolePermissionsResource>
 */
final readonly class RolePermissionsProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): RolePermissionsResource
    {
        return new RolePermissionsResource($this->queries->ask(new ListRolePermissionsQuery($this->principal->get())));
    }
}
