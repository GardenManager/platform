<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Contract;

use InvalidArgumentException;
use LogicException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;
use stdClass;

/**
 * The JSON Schema of one event type in the contracts, with the envelope it extends. A consumer projects the data of
 * an event onto the fields its schema knows before validating it, so that it accepts the new optional fields of a
 * newer producer.
 */
final readonly class EventSchema
{
    private const string BASE = 'https://contracts.invalid/events/';
    private const string TYPE = '/^([a-z][a-z0-9-]*)[.][a-z][a-z0-9-]*[.][a-z][a-z0-9-]*[.]v[1-9][0-9]*$/D';

    private Validator $validator;
    private string $uri;
    private stdClass $fields;

    /**
     * @throws InvalidArgumentException for a type that is not a versioned event type
     * @throws RuntimeException         when the schema or the envelope cannot be read
     */
    public function __construct(private string $directory, private string $type)
    {
        $file = self::file($directory, $type);
        $this->uri = self::BASE . substr($file, strlen($directory) + 1);
        $schema = self::read($file);
        $fields = $schema;
        foreach (['properties', 'data', 'properties'] as $name) {
            $fields = $fields->{$name} ?? null;
            if (!$fields instanceof stdClass) {
                throw new LogicException('Expected an object schema for event data.');
            }
        }
        $this->fields = $fields;
        $this->validator = new Validator();
        $resolver = $this->validator->resolver() ?? throw new LogicException('Missing schema resolver.');
        $resolver->registerRaw(self::read($directory . '/envelope.schema.json'), self::BASE . 'envelope.schema.json');
        $resolver->registerRaw($schema, $this->uri);
    }

    /**
     * The path of the schema of $type in the contracts in $directory.
     *
     * @throws InvalidArgumentException for a type that is not a versioned event type
     */
    public static function file(string $directory, string $type): string
    {
        if (preg_match(self::TYPE, $type, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid versioned event type.');
        }

        return sprintf('%s/%s/%s.schema.json', $directory, $matches[1], $type);
    }

    /**
     * The path of the example of the type.
     */
    public function example(): string
    {
        return substr(self::file($this->directory, $this->type), 0, -strlen('.schema.json')) . '.example.json';
    }

    /**
     * The errors of the event against the schema as JSON, or null when it is valid.
     */
    public function violations(stdClass $event): ?string
    {
        $error = $this->validator->validate($event, $this->uri)->error();

        return $error === null ? null : json_encode(new ErrorFormatter()->format($error), JSON_THROW_ON_ERROR);
    }

    /**
     * The event without the data fields the schema does not declare.
     */
    public function project(stdClass $event): stdClass
    {
        $known = clone $event;
        if (($event->data ?? null) instanceof stdClass) {
            $known->data = (object) array_intersect_key((array) $event->data, (array) $this->fields);
        }

        return $known;
    }

    /**
     * @throws RuntimeException when the file holds no JSON object
     */
    public static function read(string $path): stdClass
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new RuntimeException('Cannot read ' . $path);
        }
        $object = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (!$object instanceof stdClass) {
            throw new RuntimeException('Expected a JSON object in ' . $path);
        }

        return $object;
    }
}
