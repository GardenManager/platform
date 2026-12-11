<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\AccessToken;

use GardenManager\Platform\Security\PrincipalIdFactory;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\AttributesBasedUserProviderInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Builds the user of an access token from the value of its subject claim and the claims the token handler read.
 *
 * @implements AttributesBasedUserProviderInterface<ApiUser>
 */
final readonly class ApiUserProvider implements AttributesBasedUserProviderInterface
{
    public function __construct(
        private PrincipalIdFactory $principalIds,
    ) {}

    /**
     * @param string       $identifier the value of the subject claim
     * @param array<mixed> $attributes the claims
     */
    public function loadUserByIdentifier(string $identifier, array $attributes = []): ApiUser
    {
        $claims = [];
        foreach ($attributes as $name => $value) {
            if (is_string($name)) {
                $claims[$name] = $value;
            }
        }

        return new ApiUser($this->principalIds->fromSubject($identifier), $claims);
    }

    public function refreshUser(UserInterface $user): ApiUser
    {
        if (!$user instanceof ApiUser) {
            throw new UnsupportedUserException(sprintf('"%s" is not a %s.', $user::class, ApiUser::class));
        }

        return $user;
    }

    public function supportsClass(string $class): bool
    {
        return ApiUser::class === $class;
    }
}
