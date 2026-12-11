<?php

declare(strict_types=1);

// Writes records with large context through the JSON lines handler to the standard error of the console, which the
// writers started together share: php write-json-lines.php <writer> <records> <bytes>

use GardenManager\Platform\Observability\Log\JsonLinesHandler;
use Monolog\Level;
use Monolog\LogRecord;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$writer = is_string($arguments[1] ?? null) ? $arguments[1] : '0';
$records = (int) (is_string($arguments[2] ?? null) ? $arguments[2] : 0);
$bytes = (int) (is_string($arguments[3] ?? null) ? $arguments[3] : 0);
$handler = new JsonLinesHandler('debug');
$padding = str_repeat($writer, max(0, $bytes));
for ($number = 0; $number < $records; ++$number) {
    $handler->handle(new LogRecord(new DateTimeImmutable(), 'app', Level::Info, sprintf('writer %s record %d', $writer, $number), ['padding' => $padding]));
}
