<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

use Symfony\Component\Uid\Uuid;

/**
 * A member of a tenant, by the principal id, with the name and the email the provider last asserted.
 */
final readonly class Member
{
    public function __construct(
        public Uuid $userId,
        public ?string $displayName,
        public ?string $email,
    ) {}

    /**
     * What tells the member from others: the name, else the email, else the principal id.
     */
    public function name(): string
    {
        foreach ([$this->displayName, $this->email] as $name) {
            if (null !== $name && '' !== trim($name)) {
                return $name;
            }
        }

        return $this->userId->toRfc4122();
    }
}
