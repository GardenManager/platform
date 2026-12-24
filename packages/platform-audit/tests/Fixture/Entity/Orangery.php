<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * Audited as data of the cell although it has a tenant, which the audit refuses.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_orangery')]
#[Audit\Audited('garden.orangery', cell: true)]
final class Orangery
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $tenantId,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $id,
    ) {}
}
