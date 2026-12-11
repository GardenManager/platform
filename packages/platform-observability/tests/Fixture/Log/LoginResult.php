<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Fixture\Log;

/**
 * An object that keeps credentials in public properties, which a normalizer writes out.
 */
final readonly class LoginResult
{
    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public int $expiresIn,
    ) {}
}
