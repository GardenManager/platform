<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Domain\Persistence;

use GardenManager\Identity\User\Domain\Entity\User;
use GardenManager\Identity\User\Domain\Enum\Provisioning;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\Uid\Uuid;

#[TenantLess(reason: 'A user record is not tenant data: a user may be a member of several tenants.')]
interface UserRepository
{
    /**
     * Creates the record of the principal, or stores the display name and email when they differ from the record's.
     * Calls for the same principal at the same time leave one record.
     */
    public function provision(Uuid $principalId, ?string $displayName, ?string $email): Provisioning;

    /**
     * @throws UserNotFound
     */
    public function get(Uuid $principalId): User;

    /**
     * The users among the principals that have a record, in the order of their principal ids.
     *
     * @param list<Uuid> $principalIds
     *
     * @return list<User>
     */
    public function ofIds(array $principalIds): array;
}
