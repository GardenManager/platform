<?php

declare(strict_types=1);

/*
 * One of the callers of a test that uses ConcurrentCallers:
 * concurrent-request.php <method> <path> <subject> <advisory lock> <claims as JSON> [<body as JSON> [<idempotency key or, for a PATCH, If-Match>]].
 * A {principal} in the path stands for the principal id of the subject. A sensitive body arrives on stdin. The caller
 * boots the test kernel, waits until the lock is released, sends the request with an access token of the subject and
 * prints the status, the Idempotency-Replayed header and the body of the answer as JSON. It records its spans in
 * memory.
 */

use Doctrine\Persistence\ManagerRegistry;
use GardenManager\Identity\Kernel;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Security\PrincipalIdFactory;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

$project = dirname(__DIR__, 3);
require $project . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
$arguments = is_array($arguments) ? array_slice($arguments, 1) : [];
$method = $arguments[0] ?? null;
$path = $arguments[1] ?? null;
$subject = $arguments[2] ?? null;
$lock = $arguments[3] ?? null;
$claims = is_string($arguments[4] ?? null) ? json_decode($arguments[4], true) : null;
$input = stream_get_contents(STDIN);
$body = $arguments[5] ?? ('' === $input ? null : $input);
$key = $arguments[6] ?? null;
if (!is_string($method) || !is_string($path) || !is_string($subject) || !is_string($lock) || 1 !== preg_match('/^[0-9]+$/', $lock) || !is_array($claims)) {
    fwrite(STDERR, "usage: concurrent-request.php <method> <path> <subject> <advisory lock> <claims as JSON> [<body as JSON> [<idempotency key or, for a PATCH, If-Match>]]\n");
    exit(2);
}

new Dotenv()->bootEnv($project . '/.env');
$cellNamespace = $_SERVER['CELL_NAMESPACE'] ?? null;
if (!is_string($cellNamespace)) {
    throw new LogicException('CELL_NAMESPACE is not set.');
}
$path = str_replace('{principal}', new PrincipalIdFactory($cellNamespace)->fromSubject($subject)->toRfc4122(), $path);
// A request that writes to the outbox needs the span of its server.
$spans = RecordedSpans::start();
$kernel = new Kernel('test', true);
$kernel->boot();
$doctrine = $kernel->getContainer()->get('doctrine');
if (!$doctrine instanceof ManagerRegistry) {
    throw new LogicException('No Doctrine registry.');
}
$connection = $doctrine->getConnection();
if (!$connection instanceof Doctrine\DBAL\Connection) {
    throw new LogicException('No DBAL connection.');
}
$server = [
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer ' . StubOidcProvider::accessToken($subject, array_filter($claims, is_string(...), ARRAY_FILTER_USE_KEY)),
];
if (is_string($body)) {
    $server['CONTENT_TYPE'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json';
}
if ('PATCH' === $method && is_string($key)) {
    $server['HTTP_IF_MATCH'] = $key;
} elseif ('POST' === $method) {
    $server['HTTP_IDEMPOTENCY_KEY'] = is_string($key) ? $key : Uuid::v4()->toRfc4122();
}
$request = Request::create($path, $method, server: $server, content: is_string($body) ? $body : null);

$connection->transactional(static function (Doctrine\DBAL\Connection $connection) use ($lock): void {
    $connection->executeQuery('SELECT pg_advisory_lock_shared(CAST(? AS BIGINT))', [$lock]);
    $connection->executeQuery('SELECT pg_advisory_unlock_shared(CAST(? AS BIGINT))', [$lock]);
});

$response = $kernel->handle($request);
echo json_encode([
    'status' => $response->getStatusCode(),
    'replayed' => $response->headers->get(IdempotencyKeys::REPLAYED_HEADER),
    'body' => $response->getContent(),
], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
$spans->stop();
