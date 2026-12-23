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
     * The texts of a claim that is a text or a list, trimmed and without the blank ones and the items that are no text.
     * A missing, null or empty claim has none. Null says that the token does not tell them: `_claim_names` refers to
     * another source for a missing claim (OpenID Connect Core, section 5.6.2), or the claim is of another type.
     *
     * @return list<string>|null
     */
    public function listClaim(string $name): ?array
    {
        $value = $this->claims[$name] ?? null;
        if (null === $value) {
            $elsewhere = $this->claims['_claim_names'] ?? null;

            return is_array($elsewhere) && array_key_exists($name, $elsewhere) ? null : [];
        }
        if (is_string($value)) {
            $value = [$value];
        }
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }

        return array_values(array_filter(array_map(trim(...), array_filter($value, is_string(...))), static fn(string $text): bool => '' !== $text));
    }

    /**
     * Whether the claim is the JSON true, as an OIDC boolean claim such as email_verified asserts it.
     */
    public function claimIsTrue(string $name): bool
    {
        return true === ($this->claims[$name] ?? null);
    }
}
