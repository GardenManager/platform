<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Command;

use GardenManager\Identity\User\Application\AuthenticationAudit;
use GardenManager\Identity\User\Application\UserPrincipal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RecordLogoutCommandHandler
{
    public function __construct(
        private AuthenticationAudit $audit,
    ) {}

    public function __invoke(RecordLogoutCommand $command): void
    {
        $this->audit->loggedOut(UserPrincipal::idOf($command->principal));
    }
}
