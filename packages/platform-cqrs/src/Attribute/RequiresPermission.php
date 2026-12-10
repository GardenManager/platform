<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Attribute;

use Attribute;

/**
 * The principal needs $permission on the object of type $object whose id is the message's "<object>Id" property.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class RequiresPermission
{
    public function __construct(
        public string $permission,
        public string $object = 'tenant',
    ) {}

    public function objectProperty(): string
    {
        return $this->object . 'Id';
    }
}
