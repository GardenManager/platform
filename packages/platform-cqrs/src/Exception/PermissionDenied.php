<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Exception;

use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use RuntimeException;

final class PermissionDenied extends RuntimeException
{
    public function __construct(
        public readonly Principal $principal,
        public readonly string $permission,
        public readonly ObjectReference $object,
        public readonly string $messageClass,
    ) {
        parent::__construct(sprintf('%s lacks %s on %s for %s.', $principal, $permission, $object, $messageClass));
    }
}
