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
// doctrine:schema:drop knows no policies, and a policy that reads another table keeps that table from being dropped.
$connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($owner));
try {
    foreach ($connection->fetchFirstColumn("SELECT format('DROP POLICY %I ON %I', policyname, tablename) FROM pg_policies WHERE schemaname = 'public'") as $drop) {
        if (is_string($drop)) {
            $connection->executeStatement($drop);
        }
    }
} finally {
    $connection->close();
}
$console = [PHP_BINARY, dirname(__DIR__) . '/bin/console', '--env=test', '--no-interaction', '--quiet'];
$environment = ['DATABASE_URL' => $owner] + getenv();
foreach ([['doctrine:schema:drop', '--full-database', '--force'], ['doctrine:migrations:migrate', '--allow-no-migration']] as $command) {
    $process = proc_open([...$console, ...$command], [], $pipes, null, $environment);
    if (!is_resource($process) || 0 !== proc_close($process)) {
        throw new RuntimeException(sprintf('"%s" failed on the test database.', $command[0]));
    }
}

// Only the outbox fixture needs a versioned aggregate.
try {
    $connection->executeStatement('ALTER TABLE example ADD COLUMN sample_version integer NOT NULL DEFAULT 1');
} finally {
    $connection->close();
}
