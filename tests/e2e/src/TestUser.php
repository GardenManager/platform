<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * The test users of docker/authentik/blueprints/users.yaml.
 */
enum TestUser: string implements User
{
    /** In gm-users and gm-admins. */
    case Alice = 'alice';

    /** In gm-users. */
    case Bob = 'bob';

    public function username(): string
    {
        return $this->value;
    }

    public function displayName(): string
    {
        return match ($this) {
            self::Alice => 'Alice Example',
            self::Bob => 'Bob Example',
        };
    }

    public function password(): string
    {
        return Environment::get('DEV_USER_PASSWORD');
    }
}
