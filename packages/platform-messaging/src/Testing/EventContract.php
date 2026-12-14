<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Testing;

use InvalidArgumentException;
use LogicException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;
use stdClass;

final readonly class EventContract
{
    private const string BASE = 'https://contracts.invalid/events/';

    private Validator $validator;
    private string $schemaUri;
    private string $examplePath;
    private stdClass $fields;

    public function __construct(string $directory, string $type)
    {
        if (preg_match('/^([a-z][a-z0-9-]*)[.][a-z][a-z0-9-]*[.][a-z][a-z0-9-]*[.]v[1-9][0-9]*$/D', $type, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid versioned event type.');
        }

        $name = $matches[1] . '/' . $type;
        $this->examplePath = $directory . '/' . $name . '.example.json';
        $this->schemaUri = self::BASE . $name . '.schema.json';
        $schema = self::readObject($directory . '/' . $name . '.schema.json');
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
        $resolver->registerRaw(self::readObject($directory . '/envelope.schema.json'), self::BASE . 'envelope.schema.json');
        $resolver->registerRaw($schema, $this->schemaUri);
    }

    public function example(): stdClass
    {
        $event = self::readObject($this->examplePath);
        $this->assertProduced($event);

        return $event;
    }

    public function assertProduced(stdClass $event): void
    {
        $error = $this->validator->validate($event, $this->schemaUri)->error();
        if ($error !== null) {
            throw new InvalidArgumentException(json_encode(new ErrorFormatter()->format($error), JSON_THROW_ON_ERROR));
        }
    }

    /** @param callable(stdClass): void $handler */
    public function consume(stdClass $event, callable $handler): void
    {
        $known = clone $event;
        if (($event->data ?? null) instanceof stdClass) {
            $known->data = (object) array_intersect_key((array) $event->data, (array) $this->fields);
        }
        $this->assertProduced($known);
        $handler($known);
    }

    private static function readObject(string $path): stdClass
    {
        $json = file_get_contents($path);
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
