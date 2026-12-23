<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\GroupClaim;

use JsonException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Ulid;

/**
 * The group claim of the cell: whether the groups of the tenants follow it, its name, and the groups that its values
 * map to. GROUP_CLAIM_MAPPINGS is a JSON list of {"value": "…", "tenant": "<ULID>", "group": "<ULID>"}; a value may map
 * to several groups and a group may have several values.
 */
final readonly class GroupClaimMappings
{
    private const array FIELDS = ['value', 'tenant', 'group'];

    public function __construct(
        #[Autowire(env: 'bool:GROUP_CLAIM_ENABLED')]
        public bool $enabled,
        #[Autowire(env: 'GROUP_CLAIM_NAME')]
        public string $claim,
        #[Autowire(env: 'GROUP_CLAIM_MAPPINGS')]
        private string $mappings,
    ) {}

    /**
     * @throws InvalidGroupClaimMappings
     */
    public function validate(): void
    {
        $this->groupsOf([]);
    }

    /**
     * The groups that the values map to, compared as they are.
     *
     * @param list<string> $values
     *
     * @return array<string, list<Ulid>> by the id of every tenant that a mapping names, empty for one without such a group
     *
     * @throws InvalidGroupClaimMappings
     */
    public function groupsOf(array $values): array
    {
        if ('' === trim($this->claim)) {
            throw new InvalidGroupClaimMappings('GROUP_CLAIM_NAME is empty.');
        }
        try {
            $mappings = json_decode($this->mappings, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidGroupClaimMappings('GROUP_CLAIM_MAPPINGS is not JSON: ' . $exception->getMessage(), previous: $exception);
        }
        if (!is_array($mappings) || !array_is_list($mappings)) {
            throw new InvalidGroupClaimMappings('GROUP_CLAIM_MAPPINGS is not a JSON list.');
        }

        $held = array_fill_keys($values, true);
        $groups = [];
        foreach ($mappings as $index => $mapping) {
            [$value, $tenant, $group] = self::fields($index, $mapping);
            $groups[$tenant] ??= [];
            if (array_key_exists($value, $held)) {
                $groups[$tenant][] = Ulid::fromString($group);
            }
        }

        return $groups;
    }

    /**
     * @return array{string, string, string} the value, the tenant and the group
     */
    private static function fields(int $index, mixed $mapping): array
    {
        if (!is_array($mapping) || [] !== array_diff(self::FIELDS, array_keys($mapping)) || count($mapping) !== count(self::FIELDS)) {
            throw new InvalidGroupClaimMappings(sprintf('Mapping %d of GROUP_CLAIM_MAPPINGS does not have exactly the fields %s.', $index, implode(', ', self::FIELDS)));
        }
        $value = $mapping['value'] ?? null;
        if (!is_string($value) || '' === $value || trim($value) !== $value) {
            throw new InvalidGroupClaimMappings(sprintf('The value of mapping %d of GROUP_CLAIM_MAPPINGS is not a text without space around it.', $index));
        }

        return [$value, self::id($index, $mapping, 'tenant'), self::id($index, $mapping, 'group')];
    }

    /**
     * @param array<array-key, mixed> $mapping
     */
    private static function id(int $index, array $mapping, string $field): string
    {
        $id = $mapping[$field] ?? null;
        if (!is_string($id) || !Ulid::isValid($id, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32) || $id !== (string) Ulid::fromString($id)) {
            throw new InvalidGroupClaimMappings(sprintf('The %s of mapping %d of GROUP_CLAIM_MAPPINGS is not a ULID in canonical form.', $field, $index));
        }

        return $id;
    }
}
