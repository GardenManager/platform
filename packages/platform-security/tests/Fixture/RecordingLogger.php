<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Fixture;

use Psr\Log\AbstractLogger;
use Stringable;

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{mixed, string, array<array-key, mixed>}> */
    public array $records = [];

    /**
     * @param array<array-key, mixed> $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }

    /**
     * @return list<array{mixed, string}> each level with its message, the placeholders filled in
     */
    public function lines(): array
    {
        return array_map(static function (array $record): array {
            $values = [];
            foreach ($record[2] as $name => $value) {
                $values['{' . $name . '}'] = is_scalar($value) ? (string) $value : get_debug_type($value);
            }

            return [$record[0], strtr($record[1], $values)];
        }, $this->records);
    }
}
