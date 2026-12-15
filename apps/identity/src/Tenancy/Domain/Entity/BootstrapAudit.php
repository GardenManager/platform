<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'bootstrap_audit')]
#[Audit\NotAudited(reason: 'The local audit of the bootstrap of the cell, which belongs to no tenant.')]
final class BootstrapAudit
{
    #[ORM\Id]
    #[ORM\Column(type: 'ulid')]
    private Ulid $id;

    private function __construct(
        #[ORM\Column(length: 16)]
        private string $event,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $occurredAt,
        #[ORM\Column(type: 'uuid', nullable: true)]
        private ?Uuid $principalId,
        #[ORM\Column(length: 32, nullable: true)]
        private ?string $traceId,
    ) {
        $this->id = new Ulid();
    }

    public static function issued(DateTimeImmutable $now, bool $reissue, ?string $traceId): self
    {
        return new self($reissue ? 'reissued' : 'issued', $now, null, $traceId);
    }

    public static function redeemed(DateTimeImmutable $now, Uuid $principalId, ?string $traceId): self
    {
        return new self('redeemed', $now, $principalId, $traceId);
    }
}
