<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * Keyed by its allotment and an id, its tenant an association, as a membership of identity is.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_tray')]
#[Audit\NotAudited(reason: 'The trays of the fixture seedlings are only the target of their association.')]
final class Tray
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'tenant_id')]
        public Allotment $allotment,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $id,
    ) {}
}
