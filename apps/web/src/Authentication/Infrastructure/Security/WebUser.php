<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The signed-in user as the session keeps it: no claims and no tokens.
 */
final readonly class WebUser implements UserInterface
{
    /**
     * @param non-empty-string $principalId
     */
    public function __construct(
        public string $principalId,
        public string $displayName,
    ) {}

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getUserIdentifier(): string
    {
        return $this->principalId;
    }
}
