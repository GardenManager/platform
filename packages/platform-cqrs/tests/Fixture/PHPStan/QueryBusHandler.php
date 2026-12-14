<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final class QueryBusHandler
{
    #[AsMessageHandler('query.bus')]
    public function handle(object $message): void {}
}
