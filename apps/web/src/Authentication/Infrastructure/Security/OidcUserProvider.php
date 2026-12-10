<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\Security\PrincipalIdFactory;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\AttributesBasedUserProviderInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Builds the user of an oidc_login from the subject claim and the claims of the provider.
 *
 * @implements AttributesBasedUserProviderInterface<WebUser>
 */
final readonly class OidcUserProvider implements AttributesBasedUserProviderInterface
{
    /** Claims tried in order for the name shown to the user. */
    private const array NAME_CLAIMS = ['name', 'preferred_username'];

    public function __construct(
        private PrincipalIdFactory $principalIds,
    ) {}

    /**
     * @param string               $identifier the value of the subject claim
     * @param array<mixed> $attributes the claims of the provider
     */
    public function loadUserByIdentifier(string $identifier, array $attributes = []): WebUser
    {
        $principalId = $this->principalIds->fromSubject($identifier)->toRfc4122();
        $displayName = $principalId;
        foreach (self::NAME_CLAIMS as $claim) {
            $value = $attributes[$claim] ?? null;
            if (is_string($value) && '' !== trim($value)) {
                $displayName = trim($value);
                break;
            }
        }

        return new WebUser($principalId, $displayName);
    }

    public function refreshUser(UserInterface $user): WebUser
    {
        if (!$user instanceof WebUser) {
            throw new UnsupportedUserException(sprintf('"%s" is not a %s.', $user::class, WebUser::class));
        }

        return $user;
    }

    public function supportsClass(string $class): bool
    {
        return WebUser::class === $class;
    }
}
