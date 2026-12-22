<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Platform\Authz\Testing\TestStores;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;

require dirname(__DIR__) . '/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__) . '/.env');

// Rebuilds the test database from the migrations, as its owner, before the tests use it as the app role.
$owner = $_SERVER['MIGRATIONS_DATABASE_URL'] ?? null;
if (!is_string($owner) || '' === $owner) {
    throw new RuntimeException('MIGRATIONS_DATABASE_URL is not set; run the tests through make test.');
}
// doctrine:schema:drop knows neither policies nor functions, and a policy that reads another table keeps that table from
// being dropped.
$connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($owner));
try {
    foreach ($connection->fetchFirstColumn("SELECT format('DROP POLICY %I ON %I', policyname, tablename) FROM pg_policies WHERE schemaname = 'public' UNION ALL SELECT format('DROP FUNCTION %s', oid::regprocedure) FROM pg_proc WHERE pronamespace = 'public'::regnamespace") as $drop) {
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

// The permission checks of the run ask a store of its own with the model of contracts/authz, deleted at its end.
$openFga = $_SERVER['OPENFGA_API_URL'] ?? null;
$model = file_get_contents(dirname(__DIR__, 3) . '/contracts/authz/model.json');
if (!is_string($openFga) || '' === $openFga || false === $model) {
    throw new RuntimeException('OPENFGA_API_URL or contracts/authz/model.json is missing; run the tests through make test.');
}
$stores = new TestStores(HttpClient::create(), $openFga);
$store = $stores->create('identity-tests', $model);
foreach (['OPENFGA_STORE_ID' => $store->storeId, 'OPENFGA_MODEL_ID' => $store->modelId] as $name => $value) {
    $_SERVER[$name] = $_ENV[$name] = $value;
    putenv($name . '=' . $value);
}
register_shutdown_function(static fn() => $stores->delete($store));
