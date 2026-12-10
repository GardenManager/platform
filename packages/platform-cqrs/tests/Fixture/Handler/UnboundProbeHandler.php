<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\Handler;

use GardenManager\Platform\Cqrs\Tests\Fixture\Message\DescribeProbeQuery;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class UnboundProbeHandler
{
    public function __invoke(DescribeProbeQuery $query): string
    {
        return 'unbound';
    }
}
