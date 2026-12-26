<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationState;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationReference;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;

/**
 * The invitations of the tenants. Row-level security shows them inside their tenant only.
 */
interface InvitationRepository
{
    public function add(Invitation $invitation): void;

    public function find(Ulid $tenantId, Ulid $invitationId): ?Invitation;

    /**
     * The invitation, its row locked for update until the transaction ends.
     */
    public function findForUpdate(Ulid $tenantId, Ulid $invitationId): ?Invitation;

    /**
     * The invitation of the tenant whose token has exactly that hash, in whatever state.
     */
    public function findByToken(Ulid $tenantId, string $tokenHash): ?Invitation;

    /**
     * The invitation of the tenant whose token has exactly that hash, its row locked for update until the transaction
     * ends; none when another token replaced it before the lock was granted.
     */
    public function findByTokenForUpdate(Ulid $tenantId, string $tokenHash): ?Invitation;

    /**
     * The open invitation of the tenant for the address, in the form of Invitation::address().
     */
    public function findOpenFor(Ulid $tenantId, string $email): ?Invitation;

    /**
     * The open invitation of the tenant for the address, its row locked for update until the transaction ends; none when
     * another command closed it before the lock was granted.
     */
    public function findOpenForUpdate(Ulid $tenantId, string $email): ?Invitation;

    /**
     * The newest $limit invitations of the tenant, or of those older than $olderThan, in descending order of their ids;
     * with $state only those in it.
     *
     * @return list<Invitation>
     */
    public function newestOlderThan(Ulid $tenantId, ?Ulid $olderThan, int $limit, ?InvitationState $state = null): array;

    /**
     * The oldest $limit invitations of the tenant newer than $newerThan, in ascending order of their ids; with $state
     * only those in it.
     *
     * @return list<Invitation>
     */
    public function oldestNewerThan(Ulid $tenantId, Ulid $newerThan, int $limit, ?InvitationState $state = null): array;

    /**
     * The invitation whose token has exactly that hash, in whatever state, also outside every tenant.
     */
    #[CrossTenant(reason: 'Whoever presents a token is no member of its tenant yet; the database function shows one invitation for its exact hash and lists none.')]
    public function findByTokenHash(string $tokenHash): ?InvitationReference;

    public function remove(Invitation $invitation): void;
}
