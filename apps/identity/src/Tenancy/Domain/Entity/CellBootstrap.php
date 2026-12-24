<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use GardenManager\Identity\Tenancy\Domain\Exception\InvalidBootstrapToken;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The namespace of the cell and its first operator, who redeemed the one-time token whose hash it holds until then. The
 * audit log of the cell shows each token issued, replaced and redeemed as a change of it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cell_bootstrap')]
#[Audit\Audited('identity.cell-bootstrap', cell: true)]
#[ORM\UniqueConstraint(name: 'one_cell', columns: ['singleton'])]
#[ORM\Index(name: 'cell_operator', columns: ['operator_id'])]
final class CellBootstrap
{
    #[ORM\Column]
    #[Audit\Exclude]
    private bool $singleton = true;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $operatorId = null;

    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: 'uuid')]
        private Uuid $cellNamespace,
        #[ORM\Column(length: 64, nullable: true)]
        #[Audit\Mask]
        private ?string $tokenHash,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $expiresAt,
    ) {}

    public function id(): Ulid
    {
        return $this->id;
    }

    /**
     * The id of the cell: the namespace of its principal ids.
     */
    public function cellNamespace(): Uuid
    {
        return $this->cellNamespace;
    }

    /**
     * The principal id of the operator, null until the token is redeemed.
     */
    public function operatorId(): ?Uuid
    {
        return $this->operatorId;
    }

    public static function issue(Uuid $cellNamespace, string $hash, DateTimeImmutable $now): self
    {
        return new self(new Ulid(), $cellNamespace, $hash, $now->add(new \DateInterval('PT24H')));
    }

    public function reissue(Uuid $cellNamespace, string $hash, DateTimeImmutable $now, bool $explicit): void
    {
        if (!$this->cellNamespace->equals($cellNamespace)) {
            throw new DomainException('CELL_NAMESPACE differs from the namespace fixed at bootstrap.');
        }
        if (null !== $this->operatorId) {
            throw new DomainException('This cell already has an operator. Bootstrap is closed.');
        }
        if ($now < $this->expiresAt) {
            throw new DomainException('A bootstrap token is still active. Wait for it to expire before reissuing.');
        }
        if (!$explicit) {
            throw new DomainException('The bootstrap token expired. Use --reissue to replace it.');
        }
        $this->tokenHash = $hash;
        $this->expiresAt = $now->add(new \DateInterval('PT24H'));
    }

    public function redeem(Uuid $cellNamespace, string $hash, Uuid $principalId, DateTimeImmutable $now): void
    {
        if (!$this->cellNamespace->equals($cellNamespace) || null === $this->tokenHash || $now >= $this->expiresAt || !hash_equals($this->tokenHash, $hash)) {
            throw new InvalidBootstrapToken();
        }
        $this->operatorId = $principalId;
        $this->tokenHash = null;
    }
}
