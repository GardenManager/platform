<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Skeleton\Example\Application\Query\GetExampleQuery;

/**
 * @implements ProviderInterface<ExampleResource>
 */
final readonly class ExampleProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExampleResource
    {
        $view = $this->queries->ask(new GetExampleQuery(
            $this->principal->get(),
            $this->tenant->tenantId(),
            UriVariables::ulid($uriVariables, 'id'),
        ));

        return ExampleResource::fromView($view);
    }
}
