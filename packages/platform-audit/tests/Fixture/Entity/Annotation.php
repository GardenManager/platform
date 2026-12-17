<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * Audited with an optional association to a reading, whose key is its tenant and two ids, which the audit cannot record.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_annotation')]
#[Audit\Audited('garden.annotation')]
final class Annotation
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $tenantId,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $id,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'reading_tenant_id', referencedColumnName: 'tenant_id')]
        #[ORM\JoinColumn(name: 'sensor_id', referencedColumnName: 'sensor_id')]
        #[ORM\JoinColumn(name: 'reading_id', referencedColumnName: 'reading_id')]
        public ?Reading $reading = null,
    ) {}
}
