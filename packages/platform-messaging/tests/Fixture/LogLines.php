<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture;

use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use JsonException;
use RuntimeException;

/**
 * The log of a relay or a consumer container, as the checks require it: every line a JSON line with the fields of
 * every log line, those of librdkafka with their client and their facility or error code, and its expected lines at
 * their level.
 */
final class LogLines
{
    public const array FIELDS = ['datetime', 'level', 'channel', 'message', 'trace_id', 'span_id', 'tenant_id', 'principal_id', 'context', 'extra'];

    /**
     * @param list<string> $required <facility or error code>:<level> of lines of librdkafka the log must hold
     *
     * @return string the number of lines and of those of librdkafka by facility or error code and level
     *
     * @throws RuntimeException naming the first line that breaks a rule, or a required line that is missing
     */
    public static function check(string $output, array $required = []): string
    {
        $lines = 0;
        $librdkafka = [];
        foreach (explode("\n", $output) as $line) {
            if ('' === $line) {
                continue;
            }
            ++$lines;
            $record = self::decode($line);
            if (KafkaLog::CHANNEL !== ($record['channel'] ?? null)) {
                continue;
            }
            $key = self::librdkafka($record, $line);
            $librdkafka[$key] = ($librdkafka[$key] ?? 0) + 1;
        }
        foreach ($required as $key) {
            if (!isset($librdkafka[$key])) {
                throw new RuntimeException(sprintf('No line of librdkafka is %s.', $key));
            }
        }
        ksort($librdkafka);

        return sprintf(
            '%d JSON lines, %d of librdkafka: %s',
            $lines,
            array_sum($librdkafka),
            implode(', ', array_map(static fn(string $key, int $count): string => sprintf('%s %d', $key, $count), array_keys($librdkafka), $librdkafka)),
        );
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $line): array
    {
        try {
            $record = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Not a JSON line: ' . $line);
        }
        if (!is_array($record) || self::FIELDS !== array_keys($record)) {
            throw new RuntimeException('Not a log line with the fields of every line: ' . $line);
        }

        return $record;
    }

    /**
     * The facility or error code of a line of librdkafka and its level, as facility:level.
     *
     * @param array<mixed> $record
     */
    private static function librdkafka(array $record, string $line): string
    {
        $context = $record['context'] ?? null;
        $context = is_array($context) ? $context : [];
        $facility = $context['facility'] ?? null;
        $code = $context['code'] ?? null;
        $level = $record['level'] ?? null;
        if (is_string($facility)) {
            $source = $facility;
        } elseif (is_int($code)) {
            $source = (string) $code;
        } else {
            $source = null;
        }
        if (null === $source || !is_string($level) || !is_string($context['client'] ?? null)) {
            throw new RuntimeException('A line of librdkafka without its level, its client and its facility or error code: ' . $line);
        }
        $message = $record['message'] ?? null;
        $message = is_string($message) ? $message : '';
        foreach (KafkaLog::EXPECTED as $expected) {
            if ($expected['facility'] === $facility && str_contains($message, $expected['text']) && $expected['level'] !== $level) {
                throw new RuntimeException(sprintf('An expected line of librdkafka at %s, not %s: %s', $level, $expected['level'], $line));
            }
        }

        return sprintf('%s:%s', $source, $level);
    }
}
