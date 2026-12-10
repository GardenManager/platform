<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\Handler;

use GardenManager\Platform\Cqrs\Tests\Fixture\Message\DescribeProbeQuery;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class DescribeProbeHandler
{
    public function __invoke(DescribeProbeQuery $query): string
    {
        return 'probe of ' . $query->tenantId;
    }
}
