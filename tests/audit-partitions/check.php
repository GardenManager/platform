<?php

declare(strict_types=1);

// The client of tests/audit-partitions/check.sh, in the audit-partitions-check container: php check.php <action> ...
//   alert <name> firing|pending|inactive <seconds>
//                                            waits until vmalert reports the alert in that state; a firing alert of the
//                                            partitions names the service that reported the metric
//   metric <name> <value> <seconds>          waits until the one series of the metric in VictoriaMetrics has the value

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function wait_until(int $seconds, callable $condition, string $failure): void
{
    $deadline = microtime(true) + $seconds;
    while (!$condition()) {
        if (microtime(true) > $deadline) {
            fail($failure);
        }
        usleep(500_000);
    }
}

/**
 * @return array<mixed>
 */
function get(string $url): array
{
    $answer = file_get_contents($url);
    $body = false === $answer ? null : json_decode($answer, true, flags: JSON_THROW_ON_ERROR);

    return is_array($body) ? $body : fail("$url answered no JSON object.");
}

/**
 * The active alerts of a rule, pending or firing.
 *
 * @return list<array<mixed>>
 */
function alerts(string $name): array
{
    $alerts = get(getenv('VMALERT_URL') . '/api/v1/alerts')['data']['alerts'] ?? [];

    return array_values(array_filter(is_array($alerts) ? $alerts : [], static fn(mixed $alert): bool => is_array($alert) && $name === ($alert['name'] ?? null)));
}

/**
 * The latest sample of each series of a metric, by its labels.
 *
 * @return list<array{labels: array<mixed>, value: float}>
 */
function series(string $name): array
{
    // Without latency_offset an instant query hides the samples of the last 30 s.
    $query = http_build_query(['query' => sprintf('last_over_time({__name__="%s"}[3h])', $name), 'latency_offset' => '1ms']);
    $samples = [];
    foreach (get(getenv('METRICS_URL') . '/api/v1/query?' . $query)['data']['result'] ?? [] as $result) {
        $samples[] = ['labels' => $result['metric'] ?? [], 'value' => (float) ($result['value'][1] ?? NAN)];
    }

    return $samples;
}

$action = $argv[1] ?? '';
switch ($action) {
    case 'alert':
        [, , $name, $state, $seconds] = $argv + [null, null, '', '', '60'];
        $last = [];
        wait_until((int) $seconds, static function () use ($name, $state, &$last): bool {
            $last = alerts($name);
            if ('inactive' === $state) {
                return [] === $last;
            }

            return [] !== array_filter($last, static fn(array $alert): bool => $state === ($alert['state'] ?? null));
        }, sprintf('The alert %s is not %s within %d s: %s', $name, $state, $seconds, json_encode($last)));
        if ('firing' === $state && 'AuditPartitionMissing' === $name) {
            foreach ($last as $alert) {
                if ('audit' !== ($alert['labels']['service.name'] ?? null)) {
                    fail('The alert does not name the service audit: ' . json_encode($alert));
                }
            }
        }
        echo "The alert $name is $state.\n";
        break;

    case 'metric':
        [, , $name, $value, $seconds] = $argv + [null, null, '', '', '60'];
        $last = [];
        wait_until((int) $seconds, static function () use ($name, $value, &$last): bool {
            $last = series($name);

            return 1 === count($last) && (float) $value === $last[0]['value'];
        }, sprintf('VictoriaMetrics holds no single series of %s with the value %s within %d s: %s', $name, $value, $seconds, json_encode($last)));
        echo "VictoriaMetrics holds one series of $name, with the value $value.\n";
        break;

    default:
        fail("Unknown action $action.");
}
