<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * Audited with two identifiers besides its tenant, which the audit cannot record as one resource.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_reading')]
#[Audit\Audited('garden.reading')]
final class Reading
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $tenantId,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $sensorId,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $readingId,
    ) {}
}
