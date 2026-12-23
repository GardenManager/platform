<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Access;

use InvalidArgumentException;
use Stringable;
use Symfony\Component\Uid\Ulid;

/**
 * An object that its tenant scopes, as the authorization model names it: `<type>:<tenant id>/<id>`, such as a role or a
 * group.
 */
final readonly class TenantObject implements Stringable
{
    public function __construct(
        public string $type,
        public Ulid $tenantId,
        public Ulid $id,
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]*$/D', $type)) {
            throw new InvalidArgumentException(sprintf('"%s" is no type of the authorization model.', $type));
        }
    }

    public function __toString(): string
    {
        return sprintf('%s:%s/%s', $this->type, $this->tenantId->toBase32(), $this->id->toBase32());
    }
}
