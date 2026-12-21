<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * A user that ProviderUsers created for one test, without a tenant yet.
 */
final readonly class NewUser implements User
{
    public function __construct(
        public string $id,
        private string $username,
        private string $displayName,
        private string $password,
        public string $email,
    ) {}

    public function username(): string
    {
        return $this->username;
    }

    public function displayName(): string
    {
        return $this->displayName;
    }

    public function password(): string
    {
        return $this->password;
    }
}
