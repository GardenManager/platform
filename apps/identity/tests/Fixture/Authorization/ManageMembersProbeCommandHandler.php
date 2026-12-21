<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Authorization;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ManageMembersProbeCommandHandler
{
    public function __invoke(ManageMembersProbeCommand $command): void {}
}
