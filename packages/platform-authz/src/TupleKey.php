<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

use InvalidArgumentException;

/**
 * A relationship tuple, or the question of a Check: user, relation and object, such as `user:<principal id>`,
 * `member` and `tenant:<tenant id>`.
 */
final readonly class TupleKey
{
    public function __construct(
        public string $user,
        public string $relation,
        public string $object,
    ) {
        foreach (['user' => $user, 'relation' => $relation, 'object' => $object] as $part => $value) {
            if ('' === trim($value)) {
                throw new InvalidArgumentException(sprintf('The %s of a tuple is blank.', $part));
            }
        }
    }

    /**
     * @return array{user: string, relation: string, object: string}
     */
    public function toArray(): array
    {
        return ['user' => $this->user, 'relation' => $this->relation, 'object' => $this->object];
    }

    public function toString(): string
    {
        return sprintf('%s#%s@%s', $this->object, $this->relation, $this->user);
    }
}
