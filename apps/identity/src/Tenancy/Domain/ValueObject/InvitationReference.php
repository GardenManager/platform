<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\ValueObject;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationAlreadyAccepted;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationExpired;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationRevoked;
use Symfony\Component\Uid\Ulid;

/**
 * What the token of an invitation tells about it outside its tenant, without the address.
 */
final readonly class InvitationReference
{
    public function __construct(
        public Ulid $tenantId,
        public Ulid $invitationId,
        public InvitationStatus $status,
        public DateTimeImmutable $expiresAt,
    ) {}

    /**
     * @throws InvitationAlreadyAccepted
     * @throws InvitationRevoked
     * @throws InvitationExpired
     */
    public function assertAcceptable(DateTimeImmutable $now): void
    {
        match (true) {
            InvitationStatus::Accepted === $this->status => throw InvitationAlreadyAccepted::of($this),
            InvitationStatus::Revoked === $this->status => throw InvitationRevoked::of($this),
            $this->expiresAt <= $now => throw InvitationExpired::of($this),
            default => null,
        };
    }
}
