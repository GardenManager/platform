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
        $version = $this->connection->fetchOne(<<<'SQL'
            INSERT INTO outbox_sample (tenant_id, id, version) VALUES (?, ?, 1)
            ON CONFLICT (tenant_id, id) DO UPDATE SET version = outbox_sample.version + 1
            RETURNING version
            SQL, [$command->tenantId->toRfc4122(), $command->id->toRfc4122()]);
        if (!is_int($version)) {
            throw new RuntimeException('Expected an aggregate version.');
        }
        $data = ['resourceId' => $command->id->toBase32()];
        if ($command->details) {
            $data['details'] = ['reason' => 'Nested sample', 'labels' => ['first', 'second']];
        }
        if (null !== $command->reason) {
            $data['details'] = ['reason' => $command->reason];
        }
        if ($command->invalid) {
            $data['unexpected'] = true;
        }
        if ($command->replaceTransaction) {
            $this->connection->rollBack();
            $this->connection->beginTransaction();
        }
        $emit = fn() => $this->outbox->emit('audit.sample.recorded.v1', $command->id, $version, $data);
        if ($command->nested) {
            $this->connection->transactional($emit);
        } else {
            $emit();
        }
        if ($command->repeat) {
            $emit();
        }
        if ($command->fail) {
            throw new RuntimeException('Failed after emission.');
        }
    }
}
