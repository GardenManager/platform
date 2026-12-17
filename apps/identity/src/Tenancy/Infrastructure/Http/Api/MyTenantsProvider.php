<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListMyTenantsQuery;
use GardenManager\Platform\Api\Pagination\InvalidCursor;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;

/**
 * GET /v1/me/tenants: a page of the tenants of the principal, the first one or that of the cursor.
 *
 * @implements ProviderInterface<MyTenantsResource>
 */
final readonly class MyTenantsProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): MyTenantsResource
    {
        $cursor = $operation->getParameters()?->get('cursor', QueryParameter::class)?->getValue();
        $position = match (true) {
            is_string($cursor) => TenantCursor::decode($cursor),
            is_array($cursor) => throw InvalidCursor::of('[]'),
            default => null,
        };

        return MyTenantsResource::fromView($this->queries->ask(new ListMyTenantsQuery($this->principal->get(), $position?->after, $position?->before)));
    }
}
