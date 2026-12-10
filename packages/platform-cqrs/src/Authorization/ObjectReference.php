<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use InvalidArgumentException;
use Stringable;
use Symfony\Component\Uid\AbstractUid;

/**
 * The object a permission is checked on, such as tenant:01JF....
 */
final readonly class ObjectReference implements Stringable
{
    public function __construct(
        public string $type,
        public AbstractUid $id,
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $type)) {
            throw new InvalidArgumentException(sprintf('"%s" is not an object type.', $type));
        }
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->id->equals($other->id);
    }

    public function __toString(): string
    {
        return $this->type . ':' . $this->id;
    }
}
