<?php

declare(strict_types=1);

/*
 * One of the callers of LastUsedTenantTest: concurrent-switches.php <barrier> <callers> <rounds> <tenant id>. In each
 * round it waits until every caller reached it and makes the tenant the last-used one of the user of that round. It
 * prints the rounds in which its call changed the last-used tenant as JSON.
 */

use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use GardenManager\Web\Tests\Fixture\Valkey;
use Symfony\Component\Uid\Ulid;

require dirname(__DIR__) . '/bootstrap.php';

$arguments = $_SERVER['argv'] ?? [];
$arguments = is_array($arguments) ? array_values(array_filter(array_slice($arguments, 1), is_string(...))) : [];
if (4 !== count($arguments)) {
    fwrite(STDERR, "usage: concurrent-switches.php <barrier> <callers> <rounds> <tenant id>\n");
    exit(2);
}
[$barrier, $callers, $rounds, $tenant] = $arguments;

$valkey = Valkey::connect();
$lastUsed = new LastUsedTenant($valkey);
$tenantId = Ulid::fromString($tenant);
$deadline = microtime(true) + 60;
$changed = [];
for ($round = 0; $round < (int) $rounds; ++$round) {
    $key = $barrier . ':' . $round;
    $valkey->incr($key);
    $valkey->expire($key, 120);
    while (Valkey::count($key, $valkey) < (int) $callers) {
        if (microtime(true) > $deadline) {
            fwrite(STDERR, "The other callers did not come.\n");
            exit(1);
        }
    }
    if ($lastUsed->remember($barrier . ':user-' . $round, $tenantId)) {
        $changed[] = $round;
    }
}
echo json_encode($changed, JSON_THROW_ON_ERROR);
