<?php

declare(strict_types=1);

/*
 * One of the concurrent callers of ConcurrentProvisioningTest: start-session.php <subject> <advisory lock>.
 * It boots the test kernel, waits until the lock is released, sends POST /v1/me/session for the subject and prints
 * the status and the body of the answer as JSON.
 */

use Doctrine\Persistence\ManagerRegistry;
use GardenManager\Identity\Kernel;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

$project = dirname(__DIR__, 3);
require $project . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
$subject = is_array($arguments) ? $arguments[1] ?? null : null;
$lock = is_array($arguments) ? $arguments[2] ?? null : null;
if (!is_string($subject) || !is_string($lock) || 1 !== preg_match('/^[0-9]+$/', $lock)) {
    fwrite(STDERR, "usage: start-session.php <subject> <advisory lock>\n");
    exit(2);
}

new Dotenv()->bootEnv($project . '/.env');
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
$request = Request::create('/v1/me/session', 'POST', server: [
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer ' . StubOidcProvider::accessToken($subject),
]);

$connection->transactional(static function (Doctrine\DBAL\Connection $connection) use ($lock): void {
    $connection->executeQuery('SELECT pg_advisory_lock_shared(CAST(? AS BIGINT))', [$lock]);
    $connection->executeQuery('SELECT pg_advisory_unlock_shared(CAST(? AS BIGINT))', [$lock]);
});

// The record of the user is audited in the outbox, which needs the span of the request.
$spans = RecordedSpans::start();
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getContent()], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
$spans->stop();
