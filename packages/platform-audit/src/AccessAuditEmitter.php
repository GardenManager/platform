<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit;

use GardenManager\Platform\Audit\Access\DeniedBy;
use GardenManager\Platform\Audit\Access\TenantObject;
use GardenManager\Platform\Audit\Access\Userset;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;

/**
 * Records who was denied what and who changed who may do what in a tenant, as the audit events audit.access.denied.v1
 * and audit.permission.changed.v1 of the tenant, and outside every tenant, for which the tenant is null, as
 * audit.cell-access.denied.v1 and audit.cell-permission.changed.v1 of the cell, in the outbox, in the transaction of the
 * command. The actor of the
 * envelope is the principal of the command: the principal that was denied, or the one that changed the permission.
 * Each event is an aggregate of its own, as an audit event of a data change is.
 */
final readonly class AccessAuditEmitter
{
    public const string ACCESS_DENIED = 'audit.access.denied.v1';
    public const string PERMISSION_CHANGED = 'audit.permission.changed.v1';
    public const string CELL_ACCESS_DENIED = 'audit.cell-access.denied.v1';
    public const string CELL_PERMISSION_CHANGED = 'audit.cell-permission.changed.v1';

    private const int VERSION = 1;
    private const string RELATION = '/^[a-z][a-z0-9_]*$/D';
    private const string CLASS_NAME = '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';
    private const int MAX_LENGTH = 255;

    public function __construct(private OutboxEmitter $outbox) {}

    /**
     * @param string      $permission   the relation the principal does not hold on $object
     * @param string      $route        the name of the route of the denied request
     * @param string|null $messageClass the command or query whose permission was denied, for DeniedBy::Permission only
     */
    public function denied(?Ulid $tenantId, string $permission, ObjectReference $object, DeniedBy $deniedBy, string $route, ?string $messageClass = null): Ulid
    {
        if ('' === $route || strlen($route) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A denied request names its route, of at most 255 bytes.');
        }
        if ((DeniedBy::Permission === $deniedBy) !== (null !== $messageClass)) {
            throw new InvalidArgumentException('A denial names the class of its message exactly when the permission of a message denied it.');
        }
        if (null !== $messageClass && (1 !== preg_match(self::CLASS_NAME, $messageClass) || strlen($messageClass) > self::MAX_LENGTH)) {
            throw new InvalidArgumentException(sprintf('"%s" is no class name of at most 255 bytes.', $messageClass));
        }
        $data = [
            'permission' => self::relation($permission),
            'object' => self::object($tenantId, $object),
            'deniedBy' => $deniedBy->value,
            'route' => $route,
        ];
        if (null !== $messageClass) {
            $data['messageClass'] = $messageClass;
        }

        return $this->emit($tenantId, self::ACCESS_DENIED, self::CELL_ACCESS_DENIED, $data);
    }

    /**
     * @param Principal|Userset $subject the user, or the users of a role or group, who gained $relation on $object
     */
    public function granted(?Ulid $tenantId, Principal|Userset $subject, string $relation, ObjectReference|TenantObject $object): Ulid
    {
        return $this->changed($tenantId, 'grant', $subject, $relation, $object);
    }

    /**
     * @param Principal|Userset $subject the user, or the users of a role or group, who lost $relation on $object
     */
    public function revoked(?Ulid $tenantId, Principal|Userset $subject, string $relation, ObjectReference|TenantObject $object): Ulid
    {
        return $this->changed($tenantId, 'revoke', $subject, $relation, $object);
    }

    private function changed(?Ulid $tenantId, string $change, Principal|Userset $subject, string $relation, ObjectReference|TenantObject $object): Ulid
    {
        if ($subject instanceof Principal && PrincipalType::User !== $subject->type) {
            throw new InvalidArgumentException(sprintf('Only a user, or the users of a role or group, gains or loses a permission, not %s.', $subject));
        }
        if ($subject instanceof Userset && !$subject->tenantId->equals($tenantId)) {
            throw new InvalidArgumentException(sprintf('%s belongs to another tenant than %s.', $subject, $tenantId ?? 'the cell, which has none'));
        }

        if ($object instanceof TenantObject && !$object->tenantId->equals($tenantId)) {
            throw new InvalidArgumentException(sprintf('%s belongs to another tenant than %s.', $object, $tenantId ?? 'the cell, which has none'));
        }

        return $this->emit($tenantId, self::PERMISSION_CHANGED, self::CELL_PERMISSION_CHANGED, [
            'change' => $change,
            'subject' => (string) $subject,
            'relation' => self::relation($relation),
            'object' => self::object($tenantId, $object),
        ]);
    }

    /**
     * @param array<string, string> $data
     */
    private function emit(?Ulid $tenantId, string $type, string $cellType, array $data): Ulid
    {
        return null === $tenantId
            ? $this->outbox->emitWithoutTenant($cellType, new Ulid(), self::VERSION, $data)
            : $this->outbox->emitIn($tenantId, $type, new Ulid(), self::VERSION, $data);
    }

    private static function relation(string $relation): string
    {
        if (1 !== preg_match(self::RELATION, $relation) || strlen($relation) > self::MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf('"%s" is no relation of the authorization model.', $relation));
        }

        return $relation;
    }

    /**
     * The object as the authorization model names it: a tenant knows objects with a ULID only, the cell itself has a UUID.
     */
    private static function object(?Ulid $tenantId, ObjectReference|TenantObject $object): string
    {
        if ($object instanceof TenantObject) {
            return (string) $object;
        }
        if (null !== $tenantId && !$object->id instanceof Ulid) {
            throw new InvalidArgumentException(sprintf('The object %s has no ULID, which an audit event of access needs.', $object));
        }

        return $object->type . ':' . ($object->id instanceof Ulid ? $object->id->toBase32() : $object->id->toRfc4122());
    }
}
