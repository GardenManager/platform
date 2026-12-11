<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

use Monolog\Formatter\NormalizerFormatter;
use Monolog\LogRecord;
use stdClass;

/**
 * One JSON object per line: datetime, level, channel and message, then the trace, span, tenant and principal of the
 * record, null where there is none, then the context and the remaining extra fields as objects.
 */
final class JsonLineFormatter extends NormalizerFormatter
{
    public const string DATE_FORMAT = 'Y-m-d\TH:i:s.uP';

    public function __construct()
    {
        parent::__construct(self::DATE_FORMAT);
    }

    public function format(LogRecord $record): string
    {
        $extra = $record->extra;
        $line = [
            'datetime' => $this->formatDate($record->datetime),
            'level' => $record->level->toPsrLogLevel(),
            'channel' => $record->channel,
            'message' => $record->message,
        ];
        foreach (CorrelationProcessor::FIELDS as $field) {
            $line[$field] = is_string($extra[$field] ?? null) ? $extra[$field] : null;
            unset($extra[$field]);
        }
        $line['context'] = $this->object($record->context);
        $line['extra'] = $this->object($extra);

        return $this->toJson($line, true) . "\n";
    }

    /**
     * @param array<mixed> $fields
     */
    private function object(array $fields): stdClass
    {
        $object = new stdClass();
        foreach ((array) $this->normalize($fields) as $key => $value) {
            $object->{$key} = $value;
        }

        return $object;
    }
}
