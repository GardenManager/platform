<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionAction;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionRetention;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * The record of a partition of the audit log that the partition job created or dropped, written in the transaction of
 * the change; a drop names the retention it applied.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_partition_change')]
#[Audit\NotAudited(reason: 'The local record of the partitions of the audit log, which belong to the cell and to no tenant.')]
final class AuditPartitionChange
{
    #[ORM\Id]
    #[ORM\Column(type: 'ulid')]
    private Ulid $id;

    private function __construct(
        #[ORM\Column(type: Types::STRING, length: 16, enumType: PartitionAction::class)]
        private PartitionAction $action,
        #[ORM\Column(type: Types::STRING, length: 63)]
        private string $partitionName,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private DateTimeImmutable $firstDay,
        #[ORM\Column(type: Types::INTEGER, nullable: true)]
        private ?int $retentionMonths,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $occurredAt,
        #[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
        private ?string $traceId,
    ) {
        $this->id = new Ulid();
    }

    public static function created(PartitionMonth $month, DateTimeImmutable $now, ?string $traceId): self
    {
        return new self(PartitionAction::Create, $month->partitionName(), $month->firstDay, null, $now, $traceId);
    }

    public static function dropped(PartitionMonth $month, PartitionRetention $retention, DateTimeImmutable $now, ?string $traceId): self
    {
        return new self(PartitionAction::Drop, $month->partitionName(), $month->firstDay, $retention->months, $now, $traceId);
    }
}
