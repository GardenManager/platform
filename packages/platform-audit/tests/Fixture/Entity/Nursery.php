<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Uuid;

/**
 * Data of the cell, with a masked and an excluded field.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_nursery')]
#[Audit\Audited('garden.nursery', cell: true)]
final class Nursery
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        public Uuid $id,
        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        #[Audit\Mask]
        public ?string $owner,
        #[ORM\Column(type: Types::INTEGER)]
        public int $beds,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        #[Audit\Exclude]
        public DateTimeImmutable $updatedAt,
    ) {}
}
