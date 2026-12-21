<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * The principal needs $permission on the object of type $object whose id is the message's "<object>Id" property.
 * $accessChange marks a command that changes identity or permissions: its check reads the datastore of the checker
 * instead of an answer that may be cached.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class RequiresPermission
{
    public function __construct(
        public string $permission,
        public string $object = 'tenant',
        public bool $accessChange = false,
    ) {
        foreach (['permission' => $permission, 'object' => $object] as $name => $value) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $value)) {
                throw new InvalidArgumentException(sprintf('"%s" is not a RequiresPermission %s.', $value, $name));
            }
        }
    }

    public function objectProperty(): string
    {
        return $this->object . 'Id';
    }
}
