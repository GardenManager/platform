<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationState;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationReference;
use Symfony\Component\Uid\Ulid;

final class InMemoryInvitationRepository implements InvitationRepository
{
    /**
     * @var list<Invitation>
     */
    private array $invitations = [];

    public function add(Invitation $invitation): void
    {
        $this->invitations[] = $invitation;
    }

    public function remove(Invitation $invitation): void
    {
        $this->invitations = array_values(array_filter($this->invitations, static fn(Invitation $kept): bool => $kept !== $invitation));
    }

    public function find(Ulid $tenantId, Ulid $invitationId): ?Invitation
    {
        return array_find($this->ofTenant($tenantId), static fn(Invitation $invitation): bool => $invitation->id()->equals($invitationId));
    }

    public function findForUpdate(Ulid $tenantId, Ulid $invitationId): ?Invitation
    {
        return $this->find($tenantId, $invitationId);
    }

    public function findByToken(Ulid $tenantId, string $tokenHash): ?Invitation
    {
        return array_find($this->ofTenant($tenantId), static fn(Invitation $invitation): bool => $invitation->tokenHash() === $tokenHash);
    }

    public function findByTokenForUpdate(Ulid $tenantId, string $tokenHash): ?Invitation
    {
        return $this->findByToken($tenantId, $tokenHash);
    }

    public function findOpenFor(Ulid $tenantId, string $email): ?Invitation
    {
        return array_find($this->ofTenant($tenantId), static fn(Invitation $invitation): bool => $invitation->email() === $email);
    }

    public function findOpenForUpdate(Ulid $tenantId, string $email): ?Invitation
    {
        return $this->findOpenFor($tenantId, $email);
    }

    public function newestOlderThan(Ulid $tenantId, ?Ulid $olderThan, int $limit, ?InvitationState $state = null): array
    {
        $invitations = array_filter($this->ofTenant($tenantId), static fn(Invitation $invitation): bool => (null === $olderThan || $invitation->id()->toString() < $olderThan->toString()) && self::isIn($invitation, $state));

        return array_slice(array_reverse($invitations), 0, $limit);
    }

    public function oldestNewerThan(Ulid $tenantId, Ulid $newerThan, int $limit, ?InvitationState $state = null): array
    {
        $invitations = array_filter($this->ofTenant($tenantId), static fn(Invitation $invitation): bool => $invitation->id()->toString() > $newerThan->toString() && self::isIn($invitation, $state));

        return array_slice(array_values($invitations), 0, $limit);
    }

    public function findByTokenHash(string $tokenHash): ?InvitationReference
    {
        $invitation = array_find($this->invitations, static fn(Invitation $invitation): bool => $invitation->tokenHash() === $tokenHash);

        return null === $invitation ? null : new InvitationReference($invitation->tenantId(), $invitation->id(), $invitation->status(), $invitation->expiresAt());
    }

    private static function isIn(Invitation $invitation, ?InvitationState $state): bool
    {
        return null === $state || in_array($invitation->status(), $state->statuses(), true);
    }

    /**
     * @return list<Invitation>
     */
    private function ofTenant(Ulid $tenantId): array
    {
        $invitations = array_values(array_filter($this->invitations, static fn(Invitation $invitation): bool => $invitation->tenantId()->equals($tenantId)));
        usort($invitations, static fn(Invitation $a, Invitation $b): int => $a->id()->toString() <=> $b->id()->toString());

        return $invitations;
    }
}
