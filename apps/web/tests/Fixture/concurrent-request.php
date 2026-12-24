<?php

declare(strict_types=1);

/*
 * One of the requests of ConcurrentRefreshTest: concurrent-request.php <session id> <path> <barrier> <subject> <principal id>.
 * It boots the test kernel, counts itself in at the barrier in Valkey, waits until the test opens it and requests the
 * path with the session. It prints the status, the access tokens that identity received and the log as JSON.
 */

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Kernel;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__) . '/bootstrap.php';

$arguments = $_SERVER['argv'] ?? [];
$arguments = is_array($arguments) ? array_values(array_filter(array_slice($arguments, 1), is_string(...))) : [];
if (5 !== count($arguments)) {
    fwrite(STDERR, "usage: concurrent-request.php <session id> <path> <barrier> <subject> <principal id>\n");
    exit(2);
}
[$sessionId, $path, $barrier, $subject, $principalId] = $arguments;

$kernel = new Kernel('test', true);
$kernel->boot();
// Longer than the callers need to pass the barrier, so that all of them meet the refresh of the first.
StubOidcProvider::join($subject, 'Alice Example', 500_000);
StubIdentityApi::start($principalId, 'Alice Example');
$request = Request::create('https://app.gm.localtest.me' . $path, cookies: ['MOCKSESSID' => $sessionId]);

$valkey = Valkey::connect();
$valkey->incr($barrier . ':waiting');
$deadline = microtime(true) + 60;
while (1 !== $valkey->exists($barrier . ':open')) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "The barrier did not open.\n");
        exit(1);
    }
    usleep(1000);
}

$started = microtime(true);
$response = $kernel->handle($request);
$finished = microtime(true);
$kernel->terminate($request, $response);
echo json_encode([
    'status' => $response->getStatusCode(),
    'started' => $started,
    'finished' => $finished,
    'calls' => array_map(static fn(array $call): array => ['url' => $call['url'], 'authorization' => $call['headers']['authorization'][0] ?? null], StubIdentityApi::requests()),
    'log' => CapturedLog::output(),
], JSON_THROW_ON_ERROR);
