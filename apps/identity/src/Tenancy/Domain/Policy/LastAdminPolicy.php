<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Policy;

use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationAdminNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationLastAdmin;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * An organization keeps an admin, who creates its tenants and administers them.
 */
final readonly class LastAdminPolicy
{
    public function __construct(
        private OrganizationAdminRepository $admins,
    ) {}

    /**
     * The admin of the organization that the user is, locked for update together with every admin of the organization
     * until the transaction ends, when another admin remains.
     *
     * @throws OrganizationAdminNotFound
     * @throws OrganizationLastAdmin
     */
    public function lockForRevocation(Ulid $organizationId, Uuid $userId): OrganizationAdmin
    {
        $admins = $this->admins->ofOrganizationForUpdate($organizationId);
        foreach ($admins as $admin) {
            if (!$admin->userId()->equals($userId)) {
                continue;
            }
            if (1 === count($admins)) {
                throw OrganizationLastAdmin::of($organizationId, $userId);
            }

            return $admin;
        }

        throw OrganizationAdminNotFound::of($organizationId, $userId);
    }
}
