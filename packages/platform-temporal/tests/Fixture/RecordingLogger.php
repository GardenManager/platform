<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Keeps the messages it is given, with their placeholders filled in.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> "<level>: <message>" */
    public array $lines = [];

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $values = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value)) {
                $values['{' . $key . '}'] = (string) $value;
            }
        }
        $this->lines[] = (is_string($level) ? $level : 'unknown') . ': ' . strtr((string) $message, $values);
    }
}
