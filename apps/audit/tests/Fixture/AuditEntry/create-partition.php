<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Dotenv\Dotenv;

// Calls audit_entry_create_partition() for the day in the first argument as the owner, in a session of its own, and
// prints the name it returns or the SQLSTATE of its failure.
require dirname(__DIR__, 3) . '/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');
$url = $_SERVER['MIGRATIONS_DATABASE_URL'] ?? null;
$day = $argv[1] ?? null;
if (!is_string($url) || !is_string($day)) {
    fwrite(STDERR, "usage: create-partition.php <day>\n");
    exit(2);
}

$owner = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
try {
    $partition = $owner->fetchOne('SELECT audit_entry_create_partition(?)', [$day]);
    echo is_string($partition) ? $partition : 'no partition';
} catch (DriverException $exception) {
    echo 'SQLSTATE ', $exception->getSQLState() ?? 'unknown';
} finally {
    $owner->close();
}
