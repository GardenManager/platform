<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * Audited with associations to entities keyed by their tenant and an id: its bed through its tenant_id and bed_id, and
 * its optional tray through columns of its own; its allotment, the root of its tenant, shares its tenant_id.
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
        #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'tenant_id', nullable: false)]
        public Allotment $allotment,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'tenant_id', nullable: false)]
        #[ORM\JoinColumn(name: 'bed_id', referencedColumnName: 'id', nullable: false)]
        public Bed $bed,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tray_tenant_id', referencedColumnName: 'tenant_id')]
        #[ORM\JoinColumn(name: 'tray_id', referencedColumnName: 'id')]
        public ?Tray $tray = null,
    ) {}
}
