<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\GetInvitationQuery;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/invitations/{id}: an invitation of the tenant of the URL.
 *
 * @implements ProviderInterface<InvitationResource>
 */
final readonly class InvitationProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): InvitationResource
    {
        return InvitationResource::fromView($this->queries->ask(new GetInvitationQuery($this->principal->get(), $this->tenant->tenantId(), UriVariables::ulid($uriVariables, 'id'))));
    }
}
