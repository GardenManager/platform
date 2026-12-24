<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit;

use GardenManager\Platform\Audit\Attribute\Audited;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use InvalidArgumentException;
use stdClass;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Ulid;

/**
 * Records a change of a resource of a tenant as the audit event audit.data.changed.v1, and one of a resource of the cell,
 * which belongs to no tenant, as audit.cell-data.changed.v1, in the outbox, in the transaction of the command: before and
 * after hold the changed fields only, an empty object for a creation and a deletion. The
 * envelope carries the tenant, the actor, the principal it acts for and the trace. Each event is an aggregate of its own,
 * so the events of one resource have no order between them on the topic. The listener of the audited entities uses it
 * for every flush; a command handler calls it for a change it makes without the entity manager.
 */
final readonly class AuditEmitter
{
    public const string TYPE = 'audit.data.changed.v1';
    public const string CELL_TYPE = 'audit.cell-data.changed.v1';
    public const string MASKED = '[masked]';

    /**
     * The version of the aggregate of an audit event, a ULID of its own per event.
     */
    private const int VERSION = 1;

    public function __construct(private OutboxEmitter $outbox) {}

    /**
     * @param Ulid|null            $tenantId the tenant of the resource, null for a resource of the cell
     * @param array<string, mixed> $after    the values of the new resource, by field
     */
    public function created(?Ulid $tenantId, string $resourceType, AbstractUid $resourceId, array $after): Ulid
    {
        return $this->emit(Action::Create, $tenantId, $resourceType, $resourceId, [], $after);
    }

    /**
     * @param Ulid|null            $tenantId the tenant of the resource, null for a resource of the cell
     * @param array<string, mixed> $before   the earlier values of the changed fields
     * @param array<string, mixed> $after    their new values, for the same fields
     */
    public function updated(?Ulid $tenantId, string $resourceType, AbstractUid $resourceId, array $before, array $after): Ulid
    {
        $fields = array_keys($before);
        sort($fields);
        $changed = array_keys($after);
        sort($changed);
        if ([] === $fields || $fields !== $changed) {
            throw new InvalidArgumentException('An update names the same fields, at least one, before and after.');
        }

        return $this->emit(Action::Update, $tenantId, $resourceType, $resourceId, $before, $after);
    }

    /**
     * @param Ulid|null            $tenantId the tenant of the resource, null for a resource of the cell
     * @param array<string, mixed> $before   the values of the deleted resource, by field
     */
    public function deleted(?Ulid $tenantId, string $resourceType, AbstractUid $resourceId, array $before): Ulid
    {
        return $this->emit(Action::Delete, $tenantId, $resourceType, $resourceId, $before, []);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function emit(Action $action, ?Ulid $tenantId, string $resourceType, AbstractUid $resourceId, array $before, array $after): Ulid
    {
        if (1 !== preg_match(Audited::RESOURCE_TYPE, $resourceType)) {
            throw new InvalidArgumentException(sprintf('"%s" is no resource type of the form <service>.<resource>.', $resourceType));
        }

        $data = [
            'action' => $action->value,
            'resourceType' => $resourceType,
            'resourceId' => $resourceId->toRfc4122(),
            'before' => self::fields($before),
            'after' => self::fields($after),
        ];

        return null === $tenantId
            ? $this->outbox->emitWithoutTenant(self::CELL_TYPE, new Ulid(), self::VERSION, $data)
            : $this->outbox->emitIn($tenantId, self::TYPE, new Ulid(), self::VERSION, $data);
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function fields(array $values): stdClass
    {
        $fields = new stdClass();
        foreach ($values as $field => $value) {
            if ('' === $field) {
                throw new InvalidArgumentException('A field of an audit event needs a name.');
            }
            $value = Values::of($value);
            if (1 === preg_match('/mail/i', $field) && null !== $value && self::MASKED !== $value) {
                throw new InvalidArgumentException(sprintf('The field %s may hold an email address, which no event carries; mask or exclude it.', $field));
            }
            $fields->{$field} = $value;
        }

        return $fields;
    }
}
