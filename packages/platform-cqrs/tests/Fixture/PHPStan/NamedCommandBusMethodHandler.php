<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class NamedCommandBusMethodHandler
{
    #[AsMessageHandler(bus: 'command.bus')]
    public function handle(object $message): void {}
}
