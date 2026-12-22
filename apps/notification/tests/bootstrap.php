<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__) . '/.env');

// Rebuilds the test database from the migrations, as its owner, before the tests use it as the app role.
$owner = $_SERVER['MIGRATIONS_DATABASE_URL'] ?? null;
if (!is_string($owner) || '' === $owner) {
    throw new RuntimeException('MIGRATIONS_DATABASE_URL is not set; run the tests through make test.');
}
// The service has no entity, and without one doctrine:schema:drop leaves every table where it is.
$connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($owner));
try {
    foreach ($connection->fetchFirstColumn("SELECT format('DROP TABLE %I CASCADE', tablename) FROM pg_tables WHERE schemaname = 'public'") as $drop) {
        if (is_string($drop)) {
            $connection->executeStatement($drop);
        }
    }
} finally {
    $connection->close();
}
$console = [PHP_BINARY, dirname(__DIR__) . '/bin/console', '--env=test', '--no-interaction', '--quiet'];
$process = proc_open([...$console, 'doctrine:migrations:migrate'], [], $pipes, null, ['DATABASE_URL' => $owner] + getenv());
if (!is_resource($process) || 0 !== proc_close($process)) {
    throw new RuntimeException('The migrations failed on the test database.');
}
