<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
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

// The versioned aggregate of the outbox fixture, a tenant table of the tests only.
$sample = Table::editor()
    ->setUnquotedName('outbox_sample')
    ->setColumns(
        Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->create(),
        Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
        Column::editor()->setUnquotedName('version')->setTypeName(Types::INTEGER)->create(),
    )
    ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
    ->create();
try {
    foreach ([
        ...$connection->getDatabasePlatform()->getCreateTableSQL($sample),
        'ALTER TABLE outbox_sample ENABLE ROW LEVEL SECURITY',
        'ALTER TABLE outbox_sample FORCE ROW LEVEL SECURITY',
        <<<'SQL'
            CREATE POLICY tenant_isolation ON outbox_sample
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL,
    ] as $statement) {
        $connection->executeStatement($statement);
    }
} finally {
    $connection->close();
}
