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
 * column tenant_id, the resource its identifier besides the tenant, or the tenant itself; every other field and owning
 * to-one association is recorded, an association by the identifier of its entity, unless #[Exclude] leaves it out.
 */
final readonly class AuditedEntity
{
    private const string TENANT_COLUMN = 'tenant_id';

    /**
     * @param ClassMetadata<object> $metadata
     * @param array<string, bool>   $fields   whether each recorded field is masked
     */
    private function __construct(
        public string $resourceType,
        private EntityManagerInterface $entityManager,
        private ClassMetadata $metadata,
        private string $tenantField,
        private string $idField,
        private array $fields,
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

        $tenantField = null;
        foreach ($metadata->getFieldNames() as $field) {
            if (self::TENANT_COLUMN === $metadata->getColumnName($field)) {
                $tenantField = $field;
            }
        }
        $fields = [];
        foreach ($metadata->getAssociationMappings() as $name => $mapping) {
            if ($mapping->isToOneOwningSide()) {
                $columns = array_map(static fn(JoinColumnMapping $column): string => $column->name, $mapping->joinColumns);
                if ([self::TENANT_COLUMN] === $columns) {
                    $tenantField = $name;
                }
                $fields[] = $name;
            } elseif ($mapping->isManyToManyOwningSide() && !self::excluded($class, $name)) {
                throw new LogicException(sprintf('The audit records no many-to-many association, such as %s::$%s; exclude it.', $class->getName(), $name));
            }
        }
        if (null === $tenantField) {
            throw new LogicException(sprintf('The audited entity %s maps no tenant to the column %s.', $class->getName(), self::TENANT_COLUMN));
        }
        $ids = array_values(array_diff($metadata->getIdentifierFieldNames(), [$tenantField]));
        if (count($ids) > 1) {
            throw new LogicException(sprintf('The audited entity %s has more than one identifier besides its tenant.', $class->getName()));
        }
        $idField = $ids[0] ?? $tenantField;

        $recorded = [];
        foreach ([...$metadata->getFieldNames(), ...$fields] as $field) {
            if ($field === $tenantField || $metadata->isIdentifier($field) || self::excluded($class, $field)) {
                continue;
            }
            if ($metadata->hasAssociation($field) && $entityManager->getClassMetadata($metadata->getAssociationTargetClass($field))->isIdentifierComposite) {
                throw new LogicException(sprintf('The audit records an association by the single identifier of its entity, which %s::$%s has not; exclude it.', $class->getName(), $field));
            }
            $recorded[$field] = self::masked($class, $field);
        }

        return new self($audited[0]->newInstance()->resourceType, $entityManager, $metadata, $tenantField, $idField, $recorded);
    }

    public function tenantId(object $entity): Ulid
    {
        $tenant = $this->identifier($this->tenantField, $this->metadata->getFieldValue($entity, $this->tenantField));
        if (!$tenant instanceof Ulid) {
            throw new LogicException(sprintf('The tenant of an audited %s is no ULID.', $this->resourceType));
        }

        return $tenant;
    }

    public function resourceId(object $entity): AbstractUid
    {
        $id = $this->identifier($this->idField, $this->metadata->getFieldValue($entity, $this->idField));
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
        $values = [];
        foreach (array_keys($this->fields) as $field) {
            $values[$field] = $this->value($field, $this->metadata->getFieldValue($entity, $field));
        }

        return $values;
    }

    /**
     * The recorded fields of the data the entity was loaded with.
     *
     * @param array<string, mixed> $original
     *
     * @return array<string, mixed>
     */
    public function original(array $original): array
    {
        $values = [];
        foreach (array_keys($this->fields) as $field) {
            $values[$field] = $this->value($field, $original[$field] ?? null);
        }

        return $values;
    }

    /**
     * The recorded fields that a change set changes, before and after.
     *
     * @param array<string, array{0: mixed, 1: mixed}|object> $changeSet
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public function changes(array $changeSet): array
    {
        $before = $after = [];
        foreach ($changeSet as $field => $change) {
            if (!isset($this->fields[$field]) || !is_array($change)) {
                continue;
            }
            $old = $this->plain($field, $change[0]);
            $new = $this->plain($field, $change[1]);
            if ($old !== $new) {
                $before[$field] = $this->mask($field, $old);
                $after[$field] = $this->mask($field, $new);
            }
        }

        return [$before, $after];
    }

    private function value(string $field, mixed $value): mixed
    {
        return $this->mask($field, $this->plain($field, $value));
    }

    /**
     * The value of a field as an event holds it, before it is masked.
     */
    private function plain(string $field, mixed $value): mixed
    {
        return $this->metadata->hasAssociation($field)
            ? Values::of($this->identifier($field, $value))
            : Values::of($value, $this->metadata->getTypeOfField($field));
    }

    private function mask(string $field, mixed $value): mixed
    {
        return null !== $value && ($this->fields[$field] ?? false) ? AuditEmitter::MASKED : $value;
    }

    /**
     * The value of a field itself, or the identifier of the entity of an association.
     */
    private function identifier(string $field, mixed $value): mixed
    {
        return is_object($value) && $this->metadata->hasAssociation($field)
            ? $this->entityManager->getUnitOfWork()->getSingleIdentifierValue($value)
            : $value;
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
