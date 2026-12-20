<?php

declare(strict_types=1);

// The worker of the benchmark. A request names what to measure in its query: op (check, check10, batch10, memory,
// valkey), server (compose, cache-only, uncached), connection (reuse, fresh), consistency (default, higher) and key,
// the index of the check of run.json. The time of the call goes to Server-Timing as fga.

use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use Symfony\Component\HttpClient\HttpClient;

require __DIR__ . '/../bootstrap.php';

$run = Bench::run();
$checks = array_map(static fn(array $check): TupleKey => new TupleKey($check[0], $check[1], $check[2]), $run['checks']);
$expected = array_map(static fn(array $check): bool => $check[3], $run['checks']);
$reused = [];
foreach (array_keys(Bench::SERVERS) as $server) {
    $reused[$server] = new OpenFgaClient(HttpClient::create(), Bench::settings($server, $run['store'], $run['model']));
}
$valkey = new Redis();
$valkey->connect('valkey', 6379);
$memory = [];
$cached = [];
foreach ($reused as $server => $client) {
    $memory[$server] = new ClientCache($client, null, 10);
    $cached[$server] = new ClientCache($client, $valkey, 10);
}

$handle = static function () use ($run, $checks, $expected, $reused, $memory, $cached): void {
    $query = $_GET;
    $server = is_string($query['server'] ?? null) ? $query['server'] : 'uncached';
    $consistency = 'higher' === ($query['consistency'] ?? null) ? Consistency::HigherConsistency : Consistency::MinimizeLatency;
    $key = (int) (is_string($query['key'] ?? null) ? $query['key'] : 0) % count($checks);
    $ten = array_map(static fn(int $offset): int => ($key + $offset * 17) % count($checks), range(0, 9));

    try {
        $client = 'fresh' === ($query['connection'] ?? null)
            ? new OpenFgaClient(HttpClient::create(), Bench::settings($server, $run['store'], $run['model']))
            : $reused[$server] ?? throw new InvalidArgumentException('Unknown server ' . $server);
        $started = hrtime(true);
        $answers = match ($query['op'] ?? 'check') {
            'check' => [$key => $client->check($checks[$key], $consistency)],
            'check10' => array_combine($ten, array_map(static fn(int $index): bool => $client->check($checks[$index], $consistency), $ten)),
            'batch10' => array_combine($ten, $client->batchCheck(array_map(static fn(int $index): TupleKey => $checks[$index], $ten), $consistency)),
            'memory' => [$key => $memory[$server]->check($checks[$key])],
            'valkey' => [$key => $cached[$server]->check($checks[$key])],
            default => throw new InvalidArgumentException('Unknown op'),
        };
        $elapsed = (hrtime(true) - $started) / 1e6;
    } catch (Throwable $failure) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => $failure->getMessage()]);

        return;
    }

    $wrong = array_keys(array_filter($answers, static fn(bool $allowed, int $index): bool => $allowed !== $expected[$index], ARRAY_FILTER_USE_BOTH));
    header(sprintf('Server-Timing: fga;dur=%.3f', $elapsed));
    header('Content-Type: application/json');
    echo json_encode(['ok' => [] === $wrong, 'wrong' => $wrong]);
};

while (frankenphp_handle_request($handle)) {
    gc_collect_cycles();
}
