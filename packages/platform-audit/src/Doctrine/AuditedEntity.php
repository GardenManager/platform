<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\JoinColumnMapping;
use GardenManager\Platform\Audit\Attribute\Audited;
use GardenManager\Platform\Audit\Attribute\Exclude;
use GardenManager\Platform\Audit\Attribute\Mask;
use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Audit\Values;
use LogicException;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Ulid;

/**
 * How an entity marked #[Audited] is recorded: its tenant is the field or owning to-one association mapped to the
 * column tenant_id, one of its identifier first, the resource its identifier besides the tenant, or the tenant itself;
 * every field and owning to-one association not mapped to tenant_id is recorded unless #[Exclude] leaves it out. An
 * association is recorded by the identifier of its entity found the same way; a tenant it leaves out must be the
 * tenant of the entity. An entity of the cell maps no tenant and refers to no entity keyed by one.
 */
final readonly class AuditedEntity
{
    private const string TENANT_COLUMN = 'tenant_id';

    /**
     * @param ClassMetadata<object>                     $metadata
     * @param array<string, bool>                       $fields       whether each recorded field is masked
     * @param array<string, array{0: string, 1: ?string}> $associations the identifier field of the entity of each recorded
     *                                                                association, and the tenant field it leaves out
     */
    private function __construct(
        public string $resourceType,
        private EntityManagerInterface $entityManager,
        private ClassMetadata $metadata,
        private ?string $tenantField,
        private string $idField,
        private array $fields,
        private array $associations,
    ) {}

    /**
     * The audited entity of $entity's class, or null when its class is not audited.
     */
    public static function of(EntityManagerInterface $entityManager, object $entity): ?self
    {
        $metadata = $entityManager->getClassMetadata($entity::class);
        $class = $metadata->getReflectionClass();
        $audited = $class->getAttributes(Audited::class);
        if ([] === $audited) {
            return null;
        }

        $fields = $metadata->getFieldNames();
        foreach ($metadata->getAssociationMappings() as $name => $mapping) {
            if ($mapping->isToOneOwningSide()) {
                $fields[] = $name;
            } elseif ($mapping->isManyToManyOwningSide() && !self::excluded($class, $name)) {
                throw new LogicException(sprintf('The audit records no many-to-many association, such as %s::$%s; exclude it.', $class->getName(), $name));
            }
        }
        $tenantFields = self::tenantFields($metadata);
        $tenantField = $tenantFields[0] ?? null;
        $attribute = $audited[0]->newInstance();
        if ($attribute->cell !== (null === $tenantField)) {
            throw new LogicException(sprintf($attribute->cell ? 'The audited entity %s of the cell maps a tenant to the column %s.' : 'The audited entity %s maps no tenant to the column %s.', $class->getName(), self::TENANT_COLUMN));
        }
        $idField = self::idField($metadata, $tenantField)
            ?? throw new LogicException(sprintf('The audited entity %s has more than one identifier besides its tenant.', $class->getName()));

        $recorded = $associations = [];
        foreach ($fields as $field) {
            if (in_array($field, $tenantFields, true) || $metadata->isIdentifier($field) || self::excluded($class, $field)) {
                continue;
            }
            if ($metadata->hasAssociation($field)) {
                $target = $entityManager->getClassMetadata($metadata->getAssociationTargetClass($field));
                $targetTenant = self::tenantFields($target)[0] ?? null;
                $targetId = self::idField($target, $targetTenant)
                    ?? throw new LogicException(sprintf('The audit records an association by the one identifier of its entity besides the tenant, which %s::$%s has not; exclude it.', $class->getName(), $field));
                $associations[$field] = [$targetId, null !== $targetTenant && $targetId !== $targetTenant && $target->isIdentifier($targetTenant) ? $targetTenant : null];
            }
            $recorded[$field] = self::masked($class, $field);
        }

        return new self($attribute->resourceType, $entityManager, $metadata, $tenantField, $idField, $recorded, $associations);
    }

    /**
     * The tenant of $entity, or null for an entity of the cell.
     */
    public function tenantId(object $entity): ?Ulid
    {
        if (null === $this->tenantField) {
            return null;
        }
        $tenant = $this->key($entity, $this->tenantField);
        if (!$tenant instanceof Ulid) {
            throw new LogicException(sprintf('The tenant of an audited %s is no ULID.', $this->resourceType));
        }

        return $tenant;
    }

    public function resourceId(object $entity): AbstractUid
    {
        $id = $this->key($entity, $this->idField);
        if (!$id instanceof AbstractUid) {
            throw new LogicException(sprintf('The identifier of an audited %s is no UID.', $this->resourceType));
        }

        return $id;
    }

    /**
     * The recorded fields of $entity, as they are.
     *
     * @return array<string, mixed>
     */
    public function current(object $entity): array
    {
        $tenantId = $this->tenantId($entity);
        $values = [];
        foreach (array_keys($this->fields) as $field) {
            $values[$field] = $this->mask($field, $this->plain($field, $this->metadata->getFieldValue($entity, $field), $tenantId));
        }

        return $values;
    }

    /**
     * The recorded fields of the data $entity was loaded with.
     *
     * @return array<string, mixed>
     */
    public function original(object $entity): array
    {
        $tenantId = $this->tenantId($entity);
        $original = $this->entityManager->getUnitOfWork()->getOriginalEntityData($entity);
        $values = [];
        foreach (array_keys($this->fields) as $field) {
            $values[$field] = $this->mask($field, $this->plain($field, $original[$field] ?? null, $tenantId));
        }

        return $values;
    }

    /**
     * The recorded fields that the change set of $entity changes, before and after.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public function changes(object $entity): array
    {
        $tenantId = $this->tenantId($entity);
        $before = $after = [];
        foreach ($this->entityManager->getUnitOfWork()->getEntityChangeSet($entity) as $field => $change) {
            if (!isset($this->fields[$field]) || !is_array($change)) {
                continue;
            }
            $old = $this->plain($field, $change[0], $tenantId);
            $new = $this->plain($field, $change[1], $tenantId);
            if ($old !== $new) {
                $before[$field] = $this->mask($field, $old);
                $after[$field] = $this->mask($field, $new);
            }
        }

        return [$before, $after];
    }

    /**
     * The value of a recorded field as an event holds it, before it is masked: an association by the identifier of its
     * entity, whose tenant, when left out, is $tenantId.
     */
    private function plain(string $field, mixed $value, ?Ulid $tenantId): mixed
    {
        if (!isset($this->associations[$field])) {
            return Values::of($value, $this->metadata->getTypeOfField($field));
        }
        if (!is_object($value)) {
            return Values::of($value);
        }
        [$idField, $tenantField] = $this->associations[$field];
        if (null !== $tenantField) {
            $tenant = $this->key($value, $tenantField);
            if (!$tenant instanceof AbstractUid || $tenant->toBinary() !== $tenantId?->toBinary()) {
                throw new LogicException(sprintf('The audit records an association to an entity of its own tenant only, and %s::$%s refers to another tenant.', $this->metadata->getName(), $field));
            }
        }

        return Values::of($this->key($value, $idField));
    }

    private function mask(string $field, mixed $value): mixed
    {
        return null !== $value && ($this->fields[$field] ?? false) ? AuditEmitter::MASKED : $value;
    }

    /**
     * The value of a key field of $entity, an association by the key of its entity. Read from the entity: the unit of
     * work holds an association in a key as text.
     */
    private function key(object $entity, string $field): mixed
    {
        $metadata = $this->entityManager->getClassMetadata($entity::class);
        $value = $metadata->getFieldValue($entity, $field);
        if (!is_object($value) || !$metadata->hasAssociation($field)) {
            return $value;
        }

        return $this->key($value, $this->entityManager->getClassMetadata($metadata->getAssociationTargetClass($field))->getSingleIdentifierFieldName());
    }

    /**
     * The fields and owning to-one associations mapped to the column tenant_id alone, those of the identifier first.
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return list<string>
     */
    private static function tenantFields(ClassMetadata $metadata): array
    {
        $fields = array_filter($metadata->getFieldNames(), static fn(string $field): bool => self::TENANT_COLUMN === $metadata->getColumnName($field));
        foreach ($metadata->getAssociationMappings() as $name => $mapping) {
            if ($mapping->isToOneOwningSide() && [self::TENANT_COLUMN] === array_map(static fn(JoinColumnMapping $column): string => $column->name, $mapping->joinColumns)) {
                $fields[] = $name;
            }
        }

        return [
            ...array_filter($fields, $metadata->isIdentifier(...)),
            ...array_filter($fields, static fn(string $field): bool => !$metadata->isIdentifier($field)),
        ];
    }

    /**
     * The one identifier field besides the tenant, or the tenant itself when it is the only one; null for more than one.
     *
     * @param ClassMetadata<object> $metadata
     */
    private static function idField(ClassMetadata $metadata, ?string $tenantField): ?string
    {
        $ids = array_values(array_filter($metadata->getIdentifierFieldNames(), static fn(string $id): bool => $id !== $tenantField));

        return match (count($ids)) {
            0 => $tenantField,
            1 => $ids[0],
            default => null,
        };
    }

    /**
     * @param ReflectionClass<covariant object> $class
     */
    private static function excluded(ReflectionClass $class, string $field): bool
    {
        return [] !== (self::property($class, $field)?->getAttributes(Exclude::class) ?? []);
    }

    /**
     * @param ReflectionClass<covariant object> $class
     */
    private static function masked(ReflectionClass $class, string $field): bool
    {
        return [] !== (self::property($class, $field)?->getAttributes(Mask::class) ?? []);
    }

    /**
     * The property of a field, of its root for a field of an embeddable.
     *
     * @param ReflectionClass<covariant object> $class
     */
    private static function property(ReflectionClass $class, string $field): ?ReflectionProperty
    {
        $name = explode('.', $field, 2)[0];

        return $class->hasProperty($name) ? $class->getProperty($name) : null;
    }
}
