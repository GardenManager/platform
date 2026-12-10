<?php

declare(strict_types=1);

namespace GardenManager\Identity\Example\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Example\Application\Query\GetExampleQuery;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;

/**
 * @implements ProviderInterface<ExampleResource>
 */
final readonly class ExampleProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExampleResource
    {
        $view = $this->queries->ask(new GetExampleQuery(
            $this->principal->get(),
            UriVariables::ulid($uriVariables, 'tenantId'),
            UriVariables::ulid($uriVariables, 'id'),
        ));

        return ExampleResource::fromView($view);
    }
}
