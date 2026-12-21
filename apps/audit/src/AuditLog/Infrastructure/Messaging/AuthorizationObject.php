<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Messaging;

use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * An object of the authorization model, <type>:<ULID>, as the resource of an audit entry: the resource type is
 * <module>.<type>, with the module of contracts/authz that defines the type, so tenant:<id> is the resource
 * identity.tenant that the data changes of the tenant name too.
 */
final readonly class AuthorizationObject
{
    /**
     * The module of the authorization model that defines each type.
     */
    public const array MODULES = [
        'user' => 'identity',
        'service' => 'identity',
        'organization' => 'identity',
        'group' => 'identity',
        'role' => 'identity',
        'tenant' => 'identity',
    ];

    private function __construct(
        public string $resourceType,
        public Uuid $resourceId,
    ) {}

    /**
     * The resource of $object, or null for an object of another form or of a type the model does not define.
     */
    public static function parse(string $object): ?self
    {
        if (1 !== preg_match('/^([a-z][a-z0-9_]*):([0-7][0-9A-HJKMNP-TV-Z]{25})$/D', $object, $parts) || !isset(self::MODULES[$parts[1]])) {
            return null;
        }

        return new self(self::MODULES[$parts[1]] . '.' . $parts[1], Uuid::fromString(Ulid::fromString($parts[2])->toRfc4122()));
    }
}
