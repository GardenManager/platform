<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * A user of the provider that a test signs in as.
 */
interface User
{
    public function username(): string;

    public function displayName(): string;

    public function password(): string;
}
