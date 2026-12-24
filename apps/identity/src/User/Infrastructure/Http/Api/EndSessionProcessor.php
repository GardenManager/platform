<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\User\Application\Command\RecordLogoutCommand;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;

/**
 * DELETE /v1/me/session, the counterpart of the login hook: records the logout. The access token stays valid until it
 * expires.
 *
 * @implements ProcessorInterface<null, null>
 */
final readonly class EndSessionProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->commands->dispatch(new RecordLogoutCommand($this->principal->get()));

        return null;
    }
}
