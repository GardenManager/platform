<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Testing;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use JsonException;
use ReflectionClass;
use RuntimeException;

/**
 * The relations of an authorization model in the JSON that `fga model transform --output-format json` writes, such
 * as contracts/authz/model.json, against which a test holds the permissions that messages declare.
 */
final readonly class AuthorizationModel
{
    /**
     * @param array<string, list<string>>                $relations the relations of each type
     * @param array<string, array<string, list<string>>> $subjects  what a tuple of each relation of each type may name
     */
    private function __construct(
        private array $relations,
        private array $subjects,
    ) {}

    public static function fromFile(string $path): self
    {
        $json = file_get_contents($path);
        if (false === $json) {
            throw new RuntimeException(sprintf('The model %s cannot be read.', $path));
        }
        try {
            $model = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException(sprintf('The model %s is no JSON: %s', $path, $exception->getMessage()), 0, $exception);
        }
        $relations = $subjects = [];
        foreach (is_array($model) && is_array($model['type_definitions'] ?? null) ? $model['type_definitions'] : [] as $type) {
            if (is_array($type) && is_string($type['type'] ?? null)) {
                $relations[$type['type']] = array_values(array_filter(array_keys(is_array($type['relations'] ?? null) ? $type['relations'] : []), is_string(...)));
                $subjects[$type['type']] = self::subjectsOf($type);
            }
        }

        return [] !== $relations ? new self($relations, $subjects) : throw new RuntimeException(sprintf('The model %s defines no type.', $path));
    }

    public function defines(string $type, string $relation): bool
    {
        return in_array($relation, $this->relations[$type] ?? [], true);
    }

    /**
     * The relations of the type, in the order of the model, or none for a type the model does not define.
     *
     * @return list<string>
     */
    public function relations(string $type): array
    {
        return $this->relations[$type] ?? [];
    }

    /**
     * The relations of the type that a tuple may give to $subject, such as `user` or the userset `role#assignee`, in
     * the order of the model.
     *
     * @return list<string>
     */
    public function relationsOf(string $type, string $subject): array
    {
        return array_values(array_filter($this->relations($type), fn(string $relation): bool => in_array($subject, $this->subjects[$type][$relation] ?? [], true)));
    }

    /**
     * The permissions that the RequiresPermission of $messages declare and the model does not define.
     *
     * @param iterable<class-string> $messages
     *
     * @return list<string> such as `CreateTenantCommand requires can_create_tenant on organization`
     */
    public function undefinedPermissions(iterable $messages): array
    {
        $undefined = [];
        foreach ($messages as $message) {
            foreach (new ReflectionClass($message)->getAttributes(RequiresPermission::class) as $attribute) {
                $declaration = $attribute->newInstance();
                if (!$this->defines($declaration->object, $declaration->permission)) {
                    $undefined[] = sprintf('%s requires %s on %s', $message, $declaration->permission, $declaration->object);
                }
            }
        }

        return $undefined;
    }

    /**
     * @param array<array-key, mixed> $type
     *
     * @return array<string, list<string>>
     */
    private static function subjectsOf(array $type): array
    {
        $metadata = is_array($type['metadata'] ?? null) ? $type['metadata']['relations'] ?? null : null;
        $subjects = [];
        foreach (is_array($metadata) ? $metadata : [] as $relation => $definition) {
            $allowed = is_array($definition) ? $definition['directly_related_user_types'] ?? null : null;
            foreach (is_array($allowed) ? $allowed : [] as $subject) {
                if (is_array($subject) && is_string($subject['type'] ?? null)) {
                    $userset = $subject['relation'] ?? null;
                    $subjects[(string) $relation][] = $subject['type'] . (is_string($userset) && '' !== $userset ? '#' . $userset : '');
                }
            }
        }

        return $subjects;
    }
}
