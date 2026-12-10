<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__) . '/.env');

// Rebuilds the test database from the migrations, as its owner, before the tests use it as the app role.
$owner = $_SERVER['MIGRATIONS_DATABASE_URL'] ?? null;
if (!is_string($owner) || '' === $owner) {
    throw new RuntimeException('MIGRATIONS_DATABASE_URL is not set; run the tests through make test.');
}
$console = [PHP_BINARY, dirname(__DIR__) . '/bin/console', '--env=test', '--no-interaction', '--quiet'];
$environment = ['DATABASE_URL' => $owner] + getenv();
foreach ([['doctrine:schema:drop', '--full-database', '--force'], ['doctrine:migrations:migrate', '--allow-no-migration']] as $command) {
    $process = proc_open([...$console, ...$command], [], $pipes, null, $environment);
    if (!is_resource($process) || 0 !== proc_close($process)) {
        throw new RuntimeException(sprintf('"%s" failed on the test database.', $command[0]));
    }
}
