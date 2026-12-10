<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Domain\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Ulid;

#[ORM\Entity]
#[ORM\Table(name: 'example')]
final class Example
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: 'ulid')]
        private Ulid $tenantId,
        #[ORM\Column(type: Types::STRING, length: 255)]
        private string $name,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    public function tenantId(): Ulid
    {
        return $this->tenantId;
    }

    public function name(): string
    {
        return $this->name;
    }
}
