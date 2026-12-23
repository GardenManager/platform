<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\OpenApi;

use GardenManager\Platform\Api\Exception\ProblemException;
use GardenManager\Platform\Api\Http\Problem;
use GardenManager\Platform\Api\Http\ProblemDetailsListener;
use LogicException;
use ReflectionClass;

/**
 * A problem type that an operation can answer, with the headers of its response.
 */
final readonly class DeclaredProblem
{
    /**
     * @param array<string, array{description: string, schema: array<string, mixed>}> $headers    by name
     * @param array<string, array<string, mixed>>                                      $extensions the JSON Schema of each further member of the problem, by name
     */
    public function __construct(
        public int $status,
        public string $type,
        public string $title,
        public array $headers = [],
        public array $extensions = [],
    ) {}

    /**
     * @param class-string<ProblemException> $class
     */
    public static function of(string $class): self
    {
        // type(), title(), status() and extensionSchema() are fixed per class, and the constructors differ.
        $problem = new ReflectionClass($class)->newInstanceWithoutConstructor();

        return new self($problem->status(), $problem->type(), $problem->title(), self::headersOf($problem->status()), $problem->extensionSchema());
    }

    /**
     * The problem of an HTTP exception, whose type is the slug of the status text.
     */
    public static function ofStatus(int $status): self
    {
        $problem = Problem::forStatus($status);

        return new self($status, $problem->type, $problem->title, self::headersOf($status));
    }

    /**
     * The problem of a failed validation, the one with violations.
     */
    public static function validationFailed(): self
    {
        return new self(422, ProblemDetailsListener::VALIDATION_TYPE, ProblemDetailsListener::VALIDATION_TITLE);
    }

    /**
     * The same problem with the headers of both.
     */
    public function merge(self $other): self
    {
        if ([$this->status, $this->type, $this->title] !== [$other->status, $other->type, $other->title]) {
            throw new LogicException(sprintf('The problem type "%s" is declared as %d "%s" and as %d "%s".', $this->type, $this->status, $this->title, $other->status, $other->title));
        }

        return new self($this->status, $this->type, $this->title, $this->headers + $other->headers, $this->extensions + $other->extensions);
    }

    /**
     * The name of its schema in the document, such as GroupNotFoundProblem.
     */
    public function name(): string
    {
        return str_replace('-', '', ucwords($this->type, '-')) . 'Problem';
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'const' => $this->type],
                'title' => ['type' => 'string', 'const' => $this->title],
                'status' => ['type' => 'integer', 'const' => $this->status],
                'detail' => ['type' => 'string'],
            ],
            'required' => ['type', 'title', 'status', ...array_keys($this->extensions)],
        ];
        $schema['properties'] += $this->extensions;
        if (ProblemDetailsListener::VALIDATION_TYPE === $this->type) {
            $schema['properties']['violations'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'propertyPath' => ['type' => 'string', 'description' => 'The field or parameter; empty for the whole.'],
                        'code' => ['type' => ['string', 'null'], 'description' => 'The code of the constraint.'],
                        'message' => ['type' => 'string'],
                    ],
                    'required' => ['propertyPath', 'code', 'message'],
                ],
            ];
            $schema['required'][] = 'violations';
        }

        return $schema;
    }

    /**
     * @return array<string, array{description: string, schema: array<string, mixed>}>
     */
    private static function headersOf(int $status): array
    {
        return 429 === $status ? [
            'Retry-After' => ['description' => 'The seconds until the next attempt.', 'schema' => ['type' => 'integer', 'minimum' => 1]],
        ] : [];
    }
}
