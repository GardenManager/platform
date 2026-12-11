<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

use Monolog\Formatter\NormalizerFormatter;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Normalizes the context and the extra fields of a record, objects and exceptions included, as Monolog's normalizer
 * does, down to arrays and scalars, and applies the redaction to them and to the message, before any handler or
 * message placeholder sees them.
 */
final readonly class RedactingProcessor implements ProcessorInterface
{
    private const int MAX_DEPTH = 9;

    private NormalizerFormatter $normalizer;

    public function __construct(
        private Redaction $redaction = new Redaction(),
    ) {
        $this->normalizer = new NormalizerFormatter(JsonLineFormatter::DATE_FORMAT);
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->redaction->text($record->message),
            context: $this->redacted($record->context),
            extra: $this->redacted($record->extra),
        );
    }

    /**
     * @param array<mixed> $fields
     *
     * @return array<mixed>
     */
    private function redacted(array $fields): array
    {
        $redacted = $this->redaction->value($this->plain($fields, 0));

        return is_array($redacted) ? $redacted : [];
    }

    /**
     * The value with every object normalized, also one that the JSON form of another object holds, which Monolog's
     * normalizer leaves as it is.
     */
    private function plain(mixed $value, int $depth): mixed
    {
        if (!is_array($value)) {
            $value = $this->normalizer->normalizeValue($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        if ($depth > self::MAX_DEPTH) {
            return sprintf('Over %d levels deep, aborting normalization', self::MAX_DEPTH);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->plain($item, $depth + 1);
        }

        return $value;
    }
}
