<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Query;

use GardenManager\Audit\AuditLog\Application\View\AuditPartitionsView;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditPartitionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListAuditPartitionsQueryHandler
{
    public function __construct(
        private AuditPartitionRepository $partitions,
    ) {}

    public function __invoke(ListAuditPartitionsQuery $query): AuditPartitionsView
    {
        return new AuditPartitionsView($this->partitions->months(), $this->partitions->mayChangePartitions());
    }
}
