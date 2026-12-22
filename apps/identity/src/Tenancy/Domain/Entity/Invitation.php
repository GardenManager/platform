<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationAlreadyAccepted;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationClosed;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationExpired;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationRevoked;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationReference;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * An invitation to a tenant for whoever presents its token, whatever address their account has. It is open until it is
 * accepted or revoked, also once it expired; closing it erases the invited address. A tenant has one open invitation
 * per address.
 */
#[ORM\Entity]
#[ORM\Table(name: 'invitation')]
#[Audit\Audited('identity.invitation')]
#[ORM\UniqueConstraint(name: 'invitation_tenant_email', columns: ['tenant_id', 'email'])]
#[ORM\Index(name: 'invitation_token', columns: ['token_hash'])]
#[ORM\Index(name: 'invitation_inviter', columns: ['inviter_id'])]
final class Invitation
{
    public const string LIFETIME = 'P7D';
    public const int MAX_EMAIL_LENGTH = 254;

    private function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'tenant_id')]
        private Tenant $tenant,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: 'uuid')]
        private Uuid $inviterId,
        #[ORM\Column(type: Types::STRING, length: self::MAX_EMAIL_LENGTH, nullable: true)]
        #[Audit\Mask]
        private ?string $email,
        #[ORM\Column(type: Types::STRING, length: 64)]
        #[Audit\Mask]
        private string $tokenHash,
        #[ORM\Column(type: Types::STRING, length: 16, enumType: InvitationStatus::class)]
        private InvitationStatus $status,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $expiresAt,
        #[ORM\Column(type: Types::INTEGER)]
        #[Audit\Exclude]
        private int $version,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        #[Audit\Exclude]
        private DateTimeImmutable $updatedAt,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

    /**
     * The form in which an address is compared, stored and written to: without case.
     */
    public static function address(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function create(Tenant $tenant, Ulid $id, Uuid $inviterId, string $email, InvitationToken $token, DateTimeImmutable $now): self
    {
        return new self($tenant, $id, $inviterId, self::address($email), $token->hash(), InvitationStatus::Pending, self::expiryFrom($now), 1, $now, $now);
    }

    /**
     * Gives the invitation another token in place of the earlier one and starts its lifetime again.
     *
     * @throws InvitationClosed when it was accepted or revoked
     */
    public function resend(InvitationToken $token, DateTimeImmutable $now): void
    {
        $this->assertOpen();
        $this->tokenHash = $token->hash();
        $this->expiresAt = self::expiryFrom($now);
        $this->changed($now);
    }

    /**
     * @throws InvitationClosed when it was accepted or revoked
     */
    public function revoke(DateTimeImmutable $now): void
    {
        $this->close(InvitationStatus::Revoked, $now);
    }

    /**
     * Uses the invitation up.
     *
     * @throws InvitationAlreadyAccepted
     * @throws InvitationRevoked
     * @throws InvitationExpired
     */
    public function accept(DateTimeImmutable $now): void
    {
        $this->assertAcceptable($now);
        $this->close(InvitationStatus::Accepted, $now);
    }

    /**
     * @throws InvitationAlreadyAccepted
     * @throws InvitationRevoked
     * @throws InvitationExpired
     */
    public function assertAcceptable(DateTimeImmutable $now): void
    {
        new InvitationReference($this->tenantId(), $this->id, $this->status, $this->expiresAt)->assertAcceptable($now);
    }

    /**
     * @throws InvitationClosed when it was accepted or revoked
     */
    public function assertOpen(): void
    {
        if (InvitationStatus::Pending !== $this->status) {
            throw InvitationClosed::of($this->tenantId(), $this->id, $this->status);
        }
    }

    public function tenantId(): Ulid
    {
        return $this->tenant->tenantId();
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    /**
     * The principal id of the user who created the invitation.
     */
    public function inviterId(): Uuid
    {
        return $this->inviterId;
    }

    /**
     * The invited address, or null once the invitation is closed.
     */
    public function email(): ?string
    {
        return $this->email;
    }

    public function tokenHash(): string
    {
        return $this->tokenHash;
    }

    public function status(): InvitationStatus
    {
        return $this->status;
    }

    public function expiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /**
     * Grows with every change, from 1.
     */
    public function version(): int
    {
        return $this->version;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function close(InvitationStatus $status, DateTimeImmutable $now): void
    {
        $this->assertOpen();
        $this->email = null;
        $this->status = $status;
        $this->changed($now);
    }

    private function changed(DateTimeImmutable $now): void
    {
        ++$this->version;
        $this->updatedAt = $now;
    }

    private static function expiryFrom(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->add(new DateInterval(self::LIFETIME));
    }
}
