<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\Handler;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\CountProbesQuery;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use UnexpectedValueException;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class CountProbesHandler
{
    public function __construct(
        private Connection $connection,
    ) {}

    public function __invoke(CountProbesQuery $query): int
    {
        $count = $this->connection->fetchOne('SELECT count(*) FROM ' . RecordProbeHandler::TABLE);

        return is_numeric($count) ? (int) $count : throw new UnexpectedValueException('count(*) returned no number.');
    }
}
