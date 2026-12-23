<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\RenameTenantCommand;
use GardenManager\Identity\Tenancy\Application\Dto\RenameTenantInput;
use GardenManager\Identity\Tenancy\Application\Query\GetTenantQuery;
use GardenManager\Platform\Api\Concurrency\ExpectedVersion;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * PATCH /v1/tenants/{tenantId}: renames the tenant of the URL and answers it.
 *
 * @implements ProcessorInterface<RenameTenantInput, TenantDetailsResource>
 */
final readonly class RenameTenantProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
        private ExpectedVersion $expected,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): TenantDetailsResource
    {
        $principal = $this->principal->get();
        $tenantId = $this->tenant->tenantId();

        $this->commands->dispatch(new RenameTenantCommand($principal, $tenantId, $this->expected->get(), trim($data->name)));

        return TenantDetailsResource::fromView($this->queries->ask(new GetTenantQuery($principal, $tenantId)));
    }
}
