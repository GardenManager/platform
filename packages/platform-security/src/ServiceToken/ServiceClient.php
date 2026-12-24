<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\ServiceToken;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * The confidential client of a service at the OIDC provider, for the client credentials grant.
 */
final readonly class ServiceClient
{
    /**
     * @param non-empty-string      $id
     * @param non-empty-string      $secret
     * @param non-empty-string|null $audience the audience to ask for, for a provider that puts none into the token on its own
     */
    private function __construct(
        public string $id,
        #[SensitiveParameter]
        public string $secret,
        public ?string $audience,
    ) {}

    /**
     * @param string $audience empty to ask for none
     *
     * @throws InvalidArgumentException when a setting is missing
     */
    public static function fromEnvironment(string $id, #[SensitiveParameter] string $secret, string $audience): self
    {
        if ('' === $id) {
            throw new InvalidArgumentException('OIDC_SERVICE_CLIENT_ID is empty.');
        }
        if ('' === $secret) {
            throw new InvalidArgumentException('OIDC_SERVICE_CLIENT_SECRET is empty.');
        }

        return new self($id, $secret, '' === $audience ? null : $audience);
    }

    /**
     * @return array<string, string|null>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'secret' => '[redacted]', 'audience' => $this->audience];
    }
}
