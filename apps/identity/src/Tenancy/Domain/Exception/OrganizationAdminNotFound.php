<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class OrganizationAdminNotFound extends ProblemException
{
    public static function of(Ulid $organizationId, Uuid $userId): self
    {
        return new self(
            sprintf('User %s is no admin of organization %s.', $userId->toRfc4122(), $organizationId),
            ['organization_id' => (string) $organizationId, 'user_id' => $userId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'organization-admin-not-found';
    }

    public function title(): string
    {
        return 'Organization admin not found';
    }

    public function status(): int
    {
        return 404;
    }
}
