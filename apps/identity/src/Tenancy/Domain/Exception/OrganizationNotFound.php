<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class OrganizationNotFound extends ProblemException
{
    public static function withId(Ulid $organizationId): self
    {
        return new self(sprintf('Organization %s does not exist.', $organizationId), ['organization_id' => (string) $organizationId]);
    }

    public static function personalOf(Uuid $principalId): self
    {
        return new self(
            sprintf('Principal %s has no personal organization; POST /v1/me/sign-up creates it.', $principalId->toRfc4122()),
            ['principal_id' => $principalId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'organization-not-found';
    }

    public function title(): string
    {
        return 'Organization not found';
    }

    public function status(): int
    {
        return 404;
    }
}
