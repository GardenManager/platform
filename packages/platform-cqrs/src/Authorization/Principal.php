<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use InvalidArgumentException;
use Stringable;
use Symfony\Component\Uid\Uuid;

/**
 * Who acts: a user, identified by the UUIDv5 principal id, or a service, identified by its name.
 */
final readonly class Principal implements Stringable
{
    private function __construct(
        public PrincipalType $type,
        public string $id,
    ) {}

    public static function user(Uuid $id): self
    {
        return new self(PrincipalType::User, $id->toRfc4122());
    }

    public static function service(string $name): self
    {
        if (1 !== preg_match('/^[a-z][a-z0-9-]*$/', $name)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a service name.', $name));
        }

        return new self(PrincipalType::Service, $name);
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }

    public function __toString(): string
    {
        return $this->type->value . ':' . $this->id;
    }
}
