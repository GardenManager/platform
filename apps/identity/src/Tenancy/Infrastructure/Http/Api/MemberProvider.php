<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\GetTenantMemberQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/members/{userId}: a member of the tenant of the URL with its roles and permissions.
 *
 * @implements ProviderInterface<MemberResource>
 */
final readonly class MemberProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): MemberResource
    {
        return MemberResource::fromView($this->queries->ask(new GetTenantMemberQuery($this->principal->get(), $this->tenant->tenantId(), UserVariable::of($uriVariables))));
    }
}
