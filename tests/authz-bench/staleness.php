<?php

declare(strict_types=1);

// How long a Check keeps its earlier answer after a write, for each OpenFGA of the benchmark and with a cache in the
// client, and how soon a check fails when OpenFGA cannot be reached. Writes staleness.json.

use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\TupleKey;
use Symfony\Component\HttpClient\HttpClient;

require __DIR__ . '/bootstrap.php';

$run = Bench::run();
$client = static fn(string $server): OpenFgaClient => new OpenFgaClient(HttpClient::create(), Bench::settings($server, $run['store'], $run['model']));
$writer = $client('uncached');
$sequence = 0;
// A member tuple of a tenant of its own and the question whether its user may view the tenant.
$fresh = static function () use (&$sequence): array {
    ++$sequence;
    $tenant = sprintf('tenant:01KSTALE%018d', $sequence);
    $user = sprintf('user:00000000-0000-5000-9000-%012d', $sequence);

    return [new TupleKey($user, 'member', $tenant), new TupleKey($user, 'can_view_tenant', $tenant)];
};
$now = static fn(): float => hrtime(true) / 1e9;
// Seconds until the check gives the answer, checking every 50 ms; null after 30 s.
$until = static function (callable $check, bool $answer, float $since) use ($now): ?float {
    while ($check() !== $answer) {
        if ($now() - $since > 30) {
            return null;
        }
        usleep(50_000);
    }

    return $now() - $since;
};

$results = [];
foreach (array_keys(Bench::SERVERS) as $server) {
    $reader = $client($server);

    [$member, $question] = $fresh();
    $writer->write([$member]);
    $reader->check($question);
    $revoked = $now();
    $writer->write(deletes: [$member]);
    $results[] = ['case' => "revoke, $server, checks every 50 ms", 'stale_s' => $until(static fn(): bool => $reader->check($question), false, $revoked)];

    [$member, $question] = $fresh();
    $reader->check($question);
    $granted = $now();
    $writer->write([$member]);
    $results[] = ['case' => "grant, $server, checks every 50 ms", 'stale_s' => $until(static fn(): bool => $reader->check($question), true, $granted)];

    [$member, $question] = $fresh();
    $writer->write([$member]);
    $reader->check($question);
    $writer->write(deletes: [$member]);
    $results[] = [
        'case' => "revoke, $server, then checks of default, higher and default consistency",
        'answers' => [$reader->check($question), $reader->check($question, Consistency::HigherConsistency), $reader->check($question)],
    ];

    [$member, $question] = $fresh();
    $writer->write([$member]);
    $reader->check($question);
    $writer->write(deletes: [$member]);
    usleep(3_000_000);
    $first = $reader->check($question);
    usleep(300_000);
    $results[] = ['case' => "revoke, $server, then no check for 3 s, two checks 0.3 s apart", 'answers' => [$first, $reader->check($question)]];
}

[$member, $question] = $fresh();
$cache = new ClientCache($client('uncached'), null, 10);
$writer->write([$member]);
$cache->check($question);
$revoked = $now();
$writer->write(deletes: [$member]);
$results[] = ['case' => 'revoke, client cache of 10 s over uncached', 'stale_s' => $until(static fn(): bool => $cache->check($question), false, $revoked)];

[$member, $question] = $fresh();
$cacheOnly = $client('cache-only');
$cache = new ClientCache($cacheOnly, null, 10);
$writer->write([$member]);
$cacheOnly->check($question);
$revoked = $now();
$writer->write(deletes: [$member]);
usleep(9_000_000);
$cache->check($question);
$results[] = ['case' => 'revoke, client cache of 10 s filled 9 s later over cache-only', 'stale_s' => $until(static fn(): bool => $cache->check($question), false, $revoked)];

$failure = static function (string $url) use ($run, $now): array {
    $client = new OpenFgaClient(HttpClient::create(), new OpenFgaSettings($url, $run['store'], $run['model'], Bench::TIMEOUT));
    $started = $now();
    try {
        $client->check(new TupleKey('user:x', 'can_view_tenant', 'tenant:x'));

        return ['failed' => false];
    } catch (OpenFgaUnavailable $unavailable) {
        return ['failed' => true, 'seconds' => $now() - $started, 'timed_out' => $unavailable->timedOut, 'message' => $unavailable->getMessage()];
    }
};
$results[] = ['case' => 'unavailable: a host that does not resolve'] + $failure('http://openfga-gone:8080');
$results[] = ['case' => 'unavailable: a closed port'] + $failure('http://openfga:8099');
$results[] = ['case' => sprintf('unavailable: an address that does not answer, timeout %.1f s', Bench::TIMEOUT)] + $failure('http://10.255.255.1:8080');

file_put_contents(Bench::dir() . '/staleness.json', json_encode($results, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
