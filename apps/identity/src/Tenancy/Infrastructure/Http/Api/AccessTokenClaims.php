<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use GardenManager\Platform\Security\AccessToken\ApiService;
use GardenManager\Platform\Security\AccessToken\ApiUser;
use LogicException;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The claims of the access token of the request that the Tenancy module reads. The token of a service has none and is
 * refused with NotAUser.
 */
final readonly class AccessTokenClaims
{
    private const array DISPLAY_NAME_CLAIMS = ['name', 'preferred_username', 'email'];
    private const int NAME_LENGTH = 255;

    public function __construct(
        private Security $security,
    ) {}

    /**
     * Whether the token carries an email that the provider verified.
     */
    public function emailVerified(): bool
    {
        $user = $this->user();

        return $user->claimIsTrue('email_verified') && null !== $user->stringClaim('email');
    }

    /**
     * The name of a personal organization: "name", else "preferred_username", else "email", cut to the length of its
     * column; empty without any of them.
     */
    public function personalName(): string
    {
        $user = $this->user();
        foreach (self::DISPLAY_NAME_CLAIMS as $claim) {
            $name = $user->stringClaim($claim);
            if (null !== $name) {
                return mb_substr($name, 0, self::NAME_LENGTH);
            }
        }

        return '';
    }

    /**
     * @return list<string>|null the texts of a claim that is a text or a list, or null when the token does not tell them
     */
    public function values(string $claim): ?array
    {
        return $this->user()->listClaim($claim);
    }

    private function user(): ApiUser
    {
        $user = $this->security->getUser();
        if ($user instanceof ApiService) {
            throw NotAUser::principal(Principal::service($user->name));
        }
        if (!$user instanceof ApiUser) {
            throw new LogicException(sprintf('The user of an access token is a %s, not a %s.', get_debug_type($user), ApiUser::class));
        }

        return $user;
    }
}
