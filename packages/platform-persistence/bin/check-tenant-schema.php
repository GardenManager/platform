<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Platform\Persistence\Schema\TenantSchemaGuard;

require 'vendor/autoload.php';

$service = basename(getcwd());
try {
    $url = getenv('DATABASE_URL') ?: throw new RuntimeException('Missing owner DATABASE_URL');
    $owner = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
    if (true !== $owner->fetchOne('SELECT current_database() = ? AND current_user = ?', [$service, $service . '_owner'])) {
        throw new RuntimeException('Expected the service database and its owner');
    }

    $file = 'config/tenant-schema.json';
    $exceptions = is_file($file) ? file_get_contents($file) : '[]';
    if (false === $exceptions) {
        throw new RuntimeException('Cannot read ' . $file);
    }
    $violations = new TenantSchemaGuard($owner)->violations($exceptions);
    foreach ($violations as $message) {
        fwrite(STDERR, "$service: $message\n");
    }
    if ([] !== $violations) {
        exit(1);
    }
    echo "$service: tenant schema passed\n";
} catch (Throwable $error) {
    fwrite(STDERR, "$service: tenant schema check failed: {$error->getMessage()}\n");
    exit(2);
}
