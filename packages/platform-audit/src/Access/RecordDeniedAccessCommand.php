<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Access;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Records a request of the tenant, or of no tenant, that was denied to its principal.
 */
#[NoPermissionRequired(reason: 'It records the denial of a check, which the denied principal needs no permission for.')]
final readonly class RecordDeniedAccessCommand implements Command
{
    /**
     * @param Principal   $principal    the principal that was denied
     * @param Ulid|null   $tenantId     the tenant of the request, null for one outside every tenant
     * @param string|null $messageClass the command or query whose permission was denied
     */
    public function __construct(
        public Principal $principal,
        public ?Ulid $tenantId,
        public string $permission,
        public ObjectReference $object,
        public DeniedBy $deniedBy,
        public string $route,
        public ?string $messageClass,
    ) {}
}
