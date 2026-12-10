<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Command;

use GardenManager\Identity\User\Application\UserPrincipal;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ProvisionUserCommandHandler
{
    public function __construct(
        private UserRepository $users,
    ) {}

    public function __invoke(ProvisionUserCommand $command): void
    {
        $this->users->provision(UserPrincipal::idOf($command->principal), $command->displayName, $command->email);
    }
}
