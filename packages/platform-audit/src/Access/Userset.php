<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Access;

use InvalidArgumentException;
use Stringable;
use Symfony\Component\Uid\Ulid;

/**
 * The users who hold a relation on an object that its tenant scopes, as the authorization model names them:
 * `<type>:<tenant id>/<id>#<relation>`, such as the assignees of a role or the members of a group.
 */
final readonly class Userset implements Stringable
{
    public function __construct(
        public string $type,
        public Ulid $tenantId,
        public Ulid $id,
        public string $relation,
    ) {
        foreach ([$type, $relation] as $name) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]*$/D', $name)) {
                throw new InvalidArgumentException(sprintf('"%s" is no type or relation of the authorization model.', $name));
            }
        }
    }

    public function __toString(): string
    {
        return sprintf('%s:%s/%s#%s', $this->type, $this->tenantId->toBase32(), $this->id->toBase32(), $this->relation);
    }
}
