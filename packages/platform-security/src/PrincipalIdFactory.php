<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security;

use InvalidArgumentException;
use Symfony\Component\Uid\NilUuid;
use Symfony\Component\Uid\Uuid;

/**
 * Derives the principal id of a user from the subject the OIDC provider asserts: UUIDv5(cell namespace, subject).
 */
final readonly class PrincipalIdFactory
{
    private Uuid $cellNamespace;

    /**
     * @param string $cellNamespace the UUID fixed when the cell was bootstrapped
     */
    public function __construct(string $cellNamespace)
    {
        $namespace = Uuid::isValid($cellNamespace, Uuid::FORMAT_RFC_4122) ? Uuid::fromString($cellNamespace) : null;
        if (null === $namespace || $namespace instanceof NilUuid) {
            throw new InvalidArgumentException('The cell namespace is not a UUID other than the nil UUID.');
        }

        $this->cellNamespace = $namespace;
    }

    public function fromSubject(string $subject): Uuid
    {
        if ('' === $subject) {
            throw new InvalidArgumentException('The subject is empty.');
        }

        return Uuid::v5($this->cellNamespace, $subject);
    }
}
