<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\AccessToken;

use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The user an access token authenticates at a service API: its principal id and the claims the token handler read.
 */
final readonly class ApiUser implements UserInterface
{
    /**
     * @param array<string, mixed> $claims
     */
    public function __construct(
        public Uuid $principalId,
        private array $claims,
    ) {}

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    /**
     * The principal id, so that the security token names the principal.
     */
    public function getUserIdentifier(): string
    {
        return $this->principalId->toRfc4122();
    }

    /**
     * The value of a claim that is a string other than blank, trimmed; null for any other value or a missing claim.
     */
    public function stringClaim(string $name): ?string
    {
        $value = $this->claims[$name] ?? null;
        if (!is_string($value) || '' === trim($value)) {
            return null;
        }

        return trim($value);
    }

    /**
     * Whether the claim is the JSON true, as an OIDC boolean claim such as email_verified asserts it.
     */
    public function claimIsTrue(string $name): bool
    {
        return true === ($this->claims[$name] ?? null);
    }
}
