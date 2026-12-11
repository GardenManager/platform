<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Fixture;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Keeps every record at every level.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
    public array $records = [];

    /**
     * @param array<array-key, mixed> $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * Every record as text: the level, the message and the context, with the message, trace and previous exceptions
     * of an exception in it.
     */
    public function dump(): string
    {
        $lines = [];
        foreach ($this->records as $record) {
            $lines[] = sprintf('%s %s %s', is_string($record['level']) ? $record['level'] : '?', $record['message'], self::text($record['context']));
        }

        return implode("\n", $lines);
    }

    private static function text(mixed $value): string
    {
        if ($value instanceof \Throwable) {
            $text = $value::class . ': ' . $value->getMessage() . "\n" . $value->getTraceAsString();

            return null === $value->getPrevious() ? $text : $text . "\nprevious " . self::text($value->getPrevious());
        }
        if (is_array($value)) {
            return '{' . implode(', ', array_map(static fn(mixed $key, mixed $item): string => $key . ': ' . self::text($item), array_keys($value), $value)) . '}';
        }

        return is_scalar($value) || $value instanceof Stringable ? (string) $value : get_debug_type($value);
    }
}
