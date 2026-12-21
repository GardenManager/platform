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
     * @param array<string, list<string>> $relations the relations of each type
     */
    private function __construct(
        private array $relations,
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
        $relations = [];
        foreach (is_array($model) && is_array($model['type_definitions'] ?? null) ? $model['type_definitions'] : [] as $type) {
            if (is_array($type) && is_string($type['type'] ?? null)) {
                $relations[$type['type']] = array_values(array_filter(array_keys(is_array($type['relations'] ?? null) ? $type['relations'] : []), is_string(...)));
            }
        }

        return [] !== $relations ? new self($relations) : throw new RuntimeException(sprintf('The model %s defines no type.', $path));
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
}
