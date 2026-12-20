<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

use InvalidArgumentException;

/**
 * Selects the tuples of a Read: an object such as `tenant:<id>`, or a type such as `tenant:` together with a user,
 * optionally narrowed to a relation and a user.
 */
final readonly class TupleFilter
{
    public function __construct(
        public string $object,
        public ?string $relation = null,
        public ?string $user = null,
    ) {
        if ('' === trim($object)) {
            throw new InvalidArgumentException('The object of a tuple filter is blank.');
        }
        if (str_ends_with($object, ':') && null === $user) {
            throw new InvalidArgumentException(sprintf('A tuple filter of the type %s needs a user.', $object));
        }
    }

    /**
     * @return array{object: string, relation?: string, user?: string}
     */
    public function toArray(): array
    {
        return ['object' => $this->object]
            + (null === $this->relation ? [] : ['relation' => $this->relation])
            + (null === $this->user ? [] : ['user' => $this->user]);
    }
}
