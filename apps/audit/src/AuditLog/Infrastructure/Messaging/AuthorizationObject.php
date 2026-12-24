<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Messaging;

use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * An object of the authorization model, <type>:<ULID>, or <type>:<tenant ULID>/<ULID> for a type whose ids their tenant
 * scopes, or cell:<UUID>, as the resource of an audit entry: the resource type is <module>.<type>, with the module of contracts/authz
 * that defines the type, so tenant:<id> is the resource identity.tenant that the data changes of the tenant name too.
 */
final readonly class AuthorizationObject
{
    /**
     * The module of the authorization model that defines each type.
     */
    public const array MODULES = [
        'user' => 'identity',
        'service' => 'identity',
        'cell' => 'identity',
        'organization' => 'identity',
        'group' => 'identity',
        'role' => 'identity',
        'tenant' => 'identity',
    ];

    /**
     * The types whose ids their tenant scopes.
     */
    private const array TENANT_SCOPED = ['group', 'role'];

    /**
     * The type whose id is a UUID, the namespace of the cell.
     */
    private const string CELL = '/^cell:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/D';

    private const string ULID = '[0-7][0-9A-HJKMNP-TV-Z]{25}';

    private function __construct(
        public string $resourceType,
        public Uuid $resourceId,
    ) {}

    /**
     * The resource of $object, or null for an object of another form or of a type the model does not define.
     */
    public static function parse(string $object): ?self
    {
        if (1 === preg_match(self::CELL, $object, $parts)) {
            return new self(self::MODULES['cell'] . '.cell', Uuid::fromString($parts[1]));
        }
        if (1 !== preg_match(sprintf('~^([a-z][a-z0-9_]*):(%1$s/)?(%1$s)$~D', self::ULID), $object, $parts) || 'cell' === $parts[1] || !isset(self::MODULES[$parts[1]])) {
            return null;
        }
        if (in_array($parts[1], self::TENANT_SCOPED, true) !== ('' !== $parts[2])) {
            return null;
        }

        return new self(self::MODULES[$parts[1]] . '.' . $parts[1], Uuid::fromString(Ulid::fromString($parts[3])->toRfc4122()));
    }
}
