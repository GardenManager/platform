<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Outbox;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class WriteSampleCommandHandler
{
    public function __construct(
        private Connection $connection,
        private OutboxEmitter $outbox,
    ) {}

    public function __invoke(WriteSampleCommand $command): void
    {
        $this->connection->insert('example', [
            'tenant_id' => $command->tenantId->toRfc4122(),
            'id' => $command->id->toRfc4122(),
            'name' => 'Sample',
        ]);
        $data = ['resourceId' => $command->id->toBase32()];
        if ($command->invalid) {
            $data['unexpected'] = true;
        }
        $this->outbox->emit('audit.sample.recorded.v1', $command->id, 7, $data);
        if ($command->fail) {
            throw new RuntimeException('Failed after emission.');
        }
    }
}
