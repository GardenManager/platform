<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\Handler;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\RecordProbeCommand;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RecordProbeHandler
{
    public const string TABLE = 'cqrs_probe';

    public function __construct(
        private Connection $connection,
    ) {}

    public function __invoke(RecordProbeCommand $command): void
    {
        $this->connection->insert(self::TABLE, ['note' => $command->note]);
        if ($command->fail) {
            throw new RuntimeException('The handler failed after writing.');
        }
    }
}
