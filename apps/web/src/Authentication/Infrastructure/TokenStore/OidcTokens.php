<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\TokenStore;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * The tokens the provider issued at login. The ID token never goes to an API: the APIs would accept it too.
 */
final readonly class OidcTokens
{
    /**
     * @param int|null $accessTokenExpiresAt Unix time, when the provider reported expires_in
     */
    public function __construct(
        #[SensitiveParameter]
        public string $accessToken,
        #[SensitiveParameter]
        public string $idToken,
        #[SensitiveParameter]
        public ?string $refreshToken,
        public ?int $accessTokenExpiresAt,
    ) {
        if ('' === $accessToken || '' === $idToken || '' === $refreshToken) {
            throw new InvalidArgumentException('A token is empty.');
        }
    }

    /**
     * @return array{access_token: string, id_token: string, refresh_token: string|null, access_token_expires_at: int|null}
     */
    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'id_token' => $this->idToken,
            'refresh_token' => $this->refreshToken,
            'access_token_expires_at' => $this->accessTokenExpiresAt,
        ];
    }

    /**
     * @param array<mixed> $data as toArray() returns it
     */
    public static function fromArray(#[SensitiveParameter] array $data): self
    {
        $accessToken = $data['access_token'] ?? null;
        $idToken = $data['id_token'] ?? null;
        $refreshToken = $data['refresh_token'] ?? null;
        $expiresAt = $data['access_token_expires_at'] ?? null;
        if (!is_string($accessToken) || !is_string($idToken) || (null !== $refreshToken && !is_string($refreshToken)) || (null !== $expiresAt && !is_int($expiresAt))) {
            throw new InvalidArgumentException('The data is not a set of tokens.');
        }

        return new self($accessToken, $idToken, $refreshToken, $expiresAt);
    }

    /**
     * @return array<string, string|int|null>
     */
    public function __debugInfo(): array
    {
        return [
            'accessToken' => '[redacted]',
            'idToken' => '[redacted]',
            'refreshToken' => null === $this->refreshToken ? null : '[redacted]',
            'accessTokenExpiresAt' => $this->accessTokenExpiresAt,
        ];
    }
}
