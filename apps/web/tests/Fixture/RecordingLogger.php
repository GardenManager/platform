<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use JsonSerializable;
use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * The logger of the test environment: it keeps every record at every level across the kernels of a test, until
 * clear().
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<array-key, mixed>}> */
    private static array $records = [];

    public static function clear(): void
    {
        self::$records = [];
    }

    /**
     * @return list<array{level: string, message: string, context: array<array-key, mixed>}>
     */
    public static function records(): array
    {
        return self::$records;
    }

    /**
     * Every record as a log formatter writes it: the level, the message and the context, with the class, message,
     * trace and previous exceptions of an exception, the string of a Stringable and the JSON of any other object.
     */
    public static function dump(): string
    {
        $lines = [];
        foreach (self::$records as $record) {
            $lines[] = sprintf('%s %s %s', $record['level'], $record['message'], self::text($record['context']));
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<array-key, mixed> $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        self::$records[] = ['level' => is_string($level) ? $level : get_debug_type($level), 'message' => (string) $message, 'context' => $context];
    }

    private static function text(mixed $value): string
    {
        if ($value instanceof Throwable) {
            $text = $value::class . ': ' . $value->getMessage() . "\n" . $value->getTraceAsString();

            return null === $value->getPrevious() ? $text : $text . "\nprevious " . self::text($value->getPrevious());
        }
        if (is_array($value)) {
            return '{' . implode(', ', array_map(static fn(mixed $key, mixed $item): string => $key . ': ' . self::text($item), array_keys($value), $value)) . '}';
        }
        if ($value instanceof Stringable || is_scalar($value)) {
            return (string) $value;
        }
        if (is_object($value)) {
            return $value::class . ' ' . json_encode($value instanceof JsonSerializable ? $value : get_object_vars($value), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        return get_debug_type($value);
    }
}
