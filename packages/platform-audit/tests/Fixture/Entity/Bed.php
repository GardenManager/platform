<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Tenant data with a field of every kind the audit records.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_bed')]
#[Audit\Audited('garden.bed')]
final class Bed
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $tenantId,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $id,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public Garden $garden,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public string $name,
        #[ORM\Column(type: Types::STRING, length: 16, enumType: BedStatus::class)]
        public BedStatus $status,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $plantedAt,
        #[ORM\Column(type: 'uuid', nullable: true)]
        public ?Uuid $gardenerId = null,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        public ?string $notes = null,
        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        #[Audit\Mask]
        public ?string $label = null,
        #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
        #[Audit\Exclude]
        public ?string $lockCode = null,
    ) {}
}
