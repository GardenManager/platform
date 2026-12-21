<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class OrganizationLastAdmin extends ProblemException
{
    public static function of(Ulid $organizationId, Uuid $userId): self
    {
        return new self(
            sprintf('User %s is the last admin of organization %s; another admin has to remain.', $userId->toRfc4122(), $organizationId),
            ['organization_id' => (string) $organizationId, 'user_id' => $userId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'organization-last-admin';
    }

    public function title(): string
    {
        return 'Last admin of the organization';
    }

    public function status(): int
    {
        return 409;
    }
}
