<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Integration\Log;

use GardenManager\Platform\Observability\Log\JsonLinesHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Writers that share one output, as the worker threads of FrankenPHP share the standard output of the process: each
 * of them holds a duplicate of the same file description, and a line longer than the buffer of a pipe is written in
 * parts.
 */
#[CoversClass(JsonLinesHandler::class)]
final class ConcurrentWritersTest extends TestCase
{
    private const int WRITERS = 4;
    private const int RECORDS = 25;
    private const int BYTES = 100_000;

    public function testTheLinesOfConcurrentWritersStayWhole(): void
    {
        $script = escapeshellarg(dirname(__DIR__, 2) . '/Fixture/Log/write-json-lines.php');
        $writers = [];
        foreach (range(1, self::WRITERS) as $writer) {
            $writers[] = sprintf('php %s %d %d %d &', $script, $writer, self::RECORDS, self::BYTES);
        }
        $process = proc_open(['sh', '-c', implode(' ', $writers) . ' wait'], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $errors = $pipes[2] ?? null;
        self::assertIsResource($errors);

        $output = '';
        while (!feof($errors)) {
            $output .= (string) fread($errors, 8192);
            usleep(50);
        }
        fclose($errors);
        self::assertSame(0, proc_close($process));

        $lines = explode("\n", rtrim($output, "\n"));
        self::assertCount(self::WRITERS * self::RECORDS, $lines);
        foreach ($lines as $number => $line) {
            $record = json_decode($line, true);
            self::assertIsArray($record, sprintf('line %d is not JSON: %s…', $number, substr($line, 0, 80)));
            $context = $record['context'] ?? null;
            self::assertIsArray($context);
            self::assertIsString($context['padding'] ?? null);
            self::assertSame(self::BYTES, strlen($context['padding']), sprintf('line %d is cut', $number));
        }
    }
}
