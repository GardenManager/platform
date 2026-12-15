<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * Audited with an association to a bed, whose key is its tenant and an id, which the audit cannot record.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_seedling')]
#[Audit\Audited('garden.seedling')]
final class Seedling
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $tenantId,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $id,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'bed_tenant_id', referencedColumnName: 'tenant_id', nullable: false)]
        #[ORM\JoinColumn(name: 'bed_id', referencedColumnName: 'id', nullable: false)]
        public Bed $bed,
    ) {}
}
