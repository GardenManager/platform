<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The user identifier of the security token, which is the principal id for the users of web and of the service APIs.
 * Reads the token storage that does not mark the session as used.
 */
final readonly class SecurityTokenPrincipalId implements PrincipalIdSource
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(
        private ?TokenStorageInterface $tokens = null,
    ) {}

    public function principalId(): ?string
    {
        $identifier = $this->tokens?->getToken()?->getUserIdentifier() ?? '';

        return 1 === preg_match(self::UUID, $identifier) ? strtolower($identifier) : null;
    }
}
