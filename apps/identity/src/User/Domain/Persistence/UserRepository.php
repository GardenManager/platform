<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Domain\Persistence;

use GardenManager\Identity\User\Domain\Entity\User;
use GardenManager\Identity\User\Domain\Enum\Provisioning;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use Symfony\Component\Uid\Uuid;

/**
 * The user records. They are not tenant data, so no lookup takes a tenant.
 */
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
}
