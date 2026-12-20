<?php

declare(strict_types=1);

// Prints the results of a run of make bench-authz as Markdown tables.

require __DIR__ . '/bootstrap.php';

$dir = Bench::dir();
$variants = array_filter(array_map('trim', file($dir . '/variants.txt') ?: []));
$ms = static fn(mixed $value): string => is_int($value) || is_float($value) ? sprintf('%.2f', $value) : '-';

echo "## Machine\n\n```\n", trim((string) file_get_contents($dir . '/machine.txt')), "\n```\n\n";
echo "## Latency\n\nThe call is the time of the platform-authz method in the worker; the request is the time k6 saw.\n\n";
echo "| Variant | Query | Call p50 | p95 | p99 | max | Request p50 | p95 | p99 | Requests | Failed |\n";
echo "|---|---|---|---|---|---|---|---|---|---|---|\n";
foreach ($variants as $line) {
    [$variant] = explode(' ', $line, 2);
    $result = json_decode((string) @file_get_contents("$dir/$variant.json"), true);
    if (!is_array($result)) {
        echo "| $variant | no result | | | | | | | | | |\n";

        continue;
    }
    $call = is_array($result['call'] ?? null) ? $result['call'] : [];
    $request = is_array($result['request'] ?? null) ? $result['request'] : [];
    printf(
        "| %s | `%s` | %s | %s | %s | %s | %s | %s | %s | %s | %s %% |\n",
        $variant,
        $result['query'] ?? '',
        $ms($call['p50'] ?? null),
        $ms($call['p95'] ?? null),
        $ms($call['p99'] ?? null),
        $ms($call['max'] ?? null),
        $ms($request['p50'] ?? null),
        $ms($request['p95'] ?? null),
        $ms($request['p99'] ?? null),
        $call['count'] ?? 0,
        $ms(100 * (is_float($result['failed'] ?? null) || is_int($result['failed'] ?? null) ? $result['failed'] : 1)),
    );
}

echo "\n## Stale answers and failures\n\n| Case | Result |\n|---|---|\n";
$staleness = json_decode((string) @file_get_contents($dir . '/staleness.json'), true);
foreach (is_array($staleness) ? $staleness : [] as $result) {
    $case = $result['case'] ?? '';
    unset($result['case']);
    if (array_key_exists('stale_s', $result)) {
        $result['stale_s'] = is_float($result['stale_s']) ? sprintf('%.2f s', $result['stale_s']) : 'over 30 s';
    }
    if (isset($result['seconds']) && is_float($result['seconds'])) {
        $result['seconds'] = sprintf('%.3f s', $result['seconds']);
    }
    printf("| %s | %s |\n", $case, str_replace('|', '\|', json_encode($result, JSON_UNESCAPED_SLASHES) ?: ''));
}
