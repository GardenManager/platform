<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

use Monolog\Formatter\NormalizerFormatter;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Normalizes the context and the extra fields of a record, objects and exceptions included, as Monolog's normalizer
 * does, and applies the redaction to them and to the message, before any handler or message placeholder sees them.
 */
final readonly class RedactingProcessor implements ProcessorInterface
{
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
        $redacted = $this->redaction->value($this->normalizer->normalizeValue($fields));

        return is_array($redacted) ? $redacted : [];
    }
}
