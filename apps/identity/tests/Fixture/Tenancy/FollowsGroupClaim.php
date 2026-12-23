<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use PHPUnit\Framework\Attributes\After;
use Symfony\Component\Uid\Ulid;

/**
 * The group claim `groups` of the kernels that a test boots after the call, in processes of their own too; after the
 * test no claim is followed, as in .env.
 */
trait FollowsGroupClaim
{
    #[After]
    public function stopFollowingTheGroupClaim(): void
    {
        self::groupClaim('false', '[]');
    }

    /**
     * @param array{string, Ulid, Ulid} ...$mappings the value, the tenant and the group of each
     */
    private static function followGroupClaim(array ...$mappings): void
    {
        self::groupClaim('true', json_encode(array_map(static fn(array $mapping): array => ['value' => $mapping[0], 'tenant' => (string) $mapping[1], 'group' => (string) $mapping[2]], array_values($mappings)), JSON_THROW_ON_ERROR));
    }

    private static function groupClaim(string $enabled, string $mappings): void
    {
        foreach (['GROUP_CLAIM_ENABLED' => $enabled, 'GROUP_CLAIM_MAPPINGS' => $mappings] as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv($name . '=' . $value);
        }
    }
}
