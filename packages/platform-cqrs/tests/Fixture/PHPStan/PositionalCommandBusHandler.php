<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler('command.bus')]
final class PositionalCommandBusHandler
{
    public function __invoke(object $message): void {}
}
