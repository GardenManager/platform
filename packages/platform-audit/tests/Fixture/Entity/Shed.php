<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * Audited without a tenant, which the audit cannot record.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_shed')]
#[Audit\Audited('garden.shed')]
final class Shed
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $id,
    ) {}
}
