<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\RedeemBootstrapTokenCommand;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use SensitiveParameter;

/**
 * @implements ProcessorInterface<BootstrapResource, void>
 */
final readonly class RedeemBootstrapTokenProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
    ) {}

    public function process(#[SensitiveParameter] mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        $this->commands->dispatch(new RedeemBootstrapTokenCommand($this->principal->get(), hash('sha256', $data->token)));
    }
}
