<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupCandidatesQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListRoleMemberCandidatesQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListTenantMembersQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Uid\Ulid;

/**
 * GET /v1/tenants/{tenantId}/members: a page of the members of the tenant of the URL, the first one or that of the
 * cursor. With notInGroup, it lists only those who are not in that group, which tells who is in it, so it needs the
 * permission to manage groups, with withoutRole only those that the role is not assigned to, for who manages roles, and
 * with search only those whose name or email has it.
 *
 * @implements ProviderInterface<MembersResource>
 */
final readonly class MembersProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): MembersResource
    {
        $parameters = $operation->getParameters();
        $position = IdCursor::fromParameter(MembersResource::LIST, $parameters?->get('cursor', QueryParameter::class));
        $group = $parameters?->get('notInGroup', QueryParameter::class)?->getValue();
        $role = $parameters?->get('withoutRole', QueryParameter::class)?->getValue();
        $search = $parameters?->get('search', QueryParameter::class)?->getValue();
        $principal = $this->principal->get();
        $tenantId = $this->tenant->tenantId();

        return MembersResource::fromView($this->queries->ask(match (true) {
            count(array_filter([$group, $role, $search], is_string(...))) > 1 => throw new BadRequestHttpException('The parameters notInGroup, withoutRole and search exclude each other.'),
            is_string($group) => new ListGroupCandidatesQuery($principal, $tenantId, Ulid::fromString($group), $position?->after, $position?->before),
            is_string($role) => new ListRoleMemberCandidatesQuery($principal, $tenantId, Ulid::fromString($role), $position?->after, $position?->before),
            default => new ListTenantMembersQuery($principal, $tenantId, $position?->after, $position?->before, is_string($search) ? trim($search) : null),
        }));
    }
}
