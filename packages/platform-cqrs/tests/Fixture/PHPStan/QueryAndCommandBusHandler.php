<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final class QueryAndCommandBusHandler
{
    public function __invoke(object $message): void {}

    #[AsMessageHandler(fromTransport: 'async')]
    #[AsMessageHandler(bus: 'command.bus')]
    public function handle(object $message): void {}
}
