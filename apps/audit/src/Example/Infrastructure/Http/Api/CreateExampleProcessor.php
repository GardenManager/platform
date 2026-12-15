<?php

declare(strict_types=1);

namespace GardenManager\Audit\Example\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Audit\Example\Application\Command\CreateExampleCommand;
use GardenManager\Audit\Example\Application\Dto\CreateExampleInput;
use GardenManager\Audit\Example\Application\Query\GetExampleQuery;
use GardenManager\Audit\Example\Domain\Entity\Example;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * @implements ProcessorInterface<CreateExampleInput, ExampleResource>
 */
final readonly class CreateExampleProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ExampleResource
    {
        $principal = $this->principal->get();
        $tenantId = $this->tenant->tenantId();
        $exampleId = Example::newId();

        $this->commands->dispatch(new CreateExampleCommand($principal, $tenantId, $exampleId, $data->name));

        return ExampleResource::fromView($this->queries->ask(new GetExampleQuery($principal, $tenantId, $exampleId)));
    }
}
