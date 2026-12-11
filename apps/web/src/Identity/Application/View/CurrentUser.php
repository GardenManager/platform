<?php

declare(strict_types=1);

namespace GardenManager\Web\Identity\Application\View;

/**
 * The user record of the signed-in user, as identity keeps it.
 */
final readonly class CurrentUser
{
    public function __construct(
        public string $principalId,
        public ?string $displayName,
        public ?string $email,
    ) {}

    /**
     * The name to show: the display name, else the principal id, as for the user of the session.
     */
    public function name(): string
    {
        return null !== $this->displayName && '' !== trim($this->displayName) ? $this->displayName : $this->principalId;
    }
}
