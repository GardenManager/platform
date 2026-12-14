<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Testing;

use GardenManager\PHPStan\WorkerState;
use JsonException;
use RuntimeException;

/**
 * The standard output of the logs in the test environment: the JSON lines handler writes to this stream there, across
 * the kernels of a test, until clear().
 */
#[WorkerState(reason: 'The test harness reads one log stream across requests and clears it between tests.')]
final class CapturedLog
{
    /** @var resource|null */
    private static $stream;

    /**
     * @return resource
     */
    public static function stream()
    {
        if (null === self::$stream) {
            $stream = fopen('php://memory', 'w+');
            if (false === $stream) {
                throw new RuntimeException('The log stream could not be opened.');
            }
            self::$stream = $stream;
        }

        return self::$stream;
    }

    public static function clear(): void
    {
        ftruncate(self::stream(), 0);
        rewind(self::stream());
    }

    /**
     * Everything written so far, as written.
     */
    public static function output(): string
    {
        return (string) stream_get_contents(self::stream(), -1, 0);
    }

    /**
     * Every line written so far, without its line feed.
     *
     * @return list<string>
     */
    public static function lines(): array
    {
        $output = self::output();
        if ('' === $output) {
            return [];
        }
        if (!str_ends_with($output, "\n")) {
            throw new RuntimeException('The log output does not end with a line feed.');
        }

        return explode("\n", substr($output, 0, -1));
    }

    /**
     * Every line written so far, decoded.
     *
     * @return list<array<string, mixed>>
     *
     * @throws JsonException when a line is not a JSON object
     */
    public static function records(): array
    {
        $records = [];
        foreach (self::lines() as $line) {
            $decoded = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw new JsonException(sprintf('The log line %s is not a JSON object.', $line));
            }
            $record = [];
            foreach ($decoded as $key => $value) {
                $record[(string) $key] = $value;
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * The messages written so far at the level, or at every level.
     *
     * @return list<string>
     */
    public static function messages(?string $level = null): array
    {
        $messages = [];
        foreach (self::records() as $record) {
            if ((null === $level || $level === ($record['level'] ?? null)) && is_string($record['message'] ?? null)) {
                $messages[] = $record['message'];
            }
        }

        return $messages;
    }

    /**
     * The classes of the exceptions that the records written so far at the level carry in their context.
     *
     * @return list<string>
     */
    public static function exceptionClasses(string $level): array
    {
        $classes = [];
        foreach (self::records() as $record) {
            $context = $record['context'] ?? null;
            $exception = is_array($context) ? $context['exception'] ?? null : null;
            if ($level === ($record['level'] ?? null) && is_array($exception) && is_string($exception['class'] ?? null)) {
                $classes[] = $exception['class'];
            }
        }

        return $classes;
    }
}
