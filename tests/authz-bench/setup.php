<?php

declare(strict_types=1);

// Creates the store of the run with the model of contracts/authz from model.json, writes its tuples and the checks
// that the worker asks for to run.json: 20 organizations with 2 admins each, 10 tenants per organization with an owner,
// 4 members and a role that may manage the members, and 200 checks of the permissions of tenant, about half allowed.

use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\Testing\TestStores;
use GardenManager\Platform\Authz\TupleKey;
use Symfony\Component\HttpClient\HttpClient;

require __DIR__ . '/bootstrap.php';

srand(99);
$http = HttpClient::create();
$model = (string) file_get_contents(Bench::dir() . '/model.json');
$settings = new TestStores($http, Bench::SERVERS['uncached'])->create('authz-bench', $model, Bench::TIMEOUT);
$client = new OpenFgaClient($http, $settings);

$users = 1000;
$user = static fn(int $index): string => sprintf('user:00000000-0000-5000-8000-%012d', $index);
$tuples = [];
$tenants = [];
for ($organization = 0; $organization < 20; ++$organization) {
    $org = sprintf('organization:01KORG%020d', $organization);
    $admins = [random_int(0, $users - 1), random_int(0, $users - 1)];
    foreach ($admins as $admin) {
        $tuples[] = new TupleKey($user($admin), 'admin', $org);
    }
    for ($index = 0; $index < 10; ++$index) {
        $tenant = sprintf('tenant:01KTEN%020d', $organization * 10 + $index);
        $role = sprintf('role:%s/01KROLE%019d', substr($tenant, 7), $index);
        $owner = random_int(0, $users - 1);
        $members = [random_int(0, $users - 1), random_int(0, $users - 1), random_int(0, $users - 1), random_int(0, $users - 1)];
        $tuples[] = new TupleKey($org, 'organization', $tenant);
        $tuples[] = new TupleKey($user($owner), 'owner', $tenant);
        foreach (array_unique($members) as $member) {
            $tuples[] = new TupleKey($user($member), 'member', $tenant);
        }
        $tuples[] = new TupleKey($tenant, 'tenant', $role);
        $tuples[] = new TupleKey($user($members[0]), 'assignee', $role);
        $tuples[] = new TupleKey($role . '#assignee', 'can_manage_members', $tenant);
        $tenants[] = ['tenant' => $tenant, 'owner' => $owner, 'members' => $members, 'admins' => $admins];
    }
}
foreach (array_chunk(array_values(array_unique($tuples, SORT_REGULAR)), OpenFgaClient::MAX_TUPLES_PER_WRITE) as $chunk) {
    $client->write($chunk);
}

$relations = ['can_view_tenant', 'can_manage_tenant', 'can_manage_members', 'can_view_audit_log'];
$checks = [];
for ($index = 0; $index < 200; ++$index) {
    $tenant = $tenants[random_int(0, count($tenants) - 1)];
    $who = match ($index % 4) {
        0 => $tenant['owner'],
        1 => $tenant['members'][random_int(0, 3)],
        2 => $tenant['admins'][random_int(0, 1)],
        default => random_int(0, $users - 1),
    };
    $checks[] = new TupleKey($user($who), $relations[intdiv($index, 4) % 4], $tenant['tenant']);
}
$answers = [];
foreach (array_chunk($checks, 50) as $chunk) {
    $answers = [...$answers, ...$client->batchCheck($chunk)];
}

file_put_contents(Bench::dir() . '/run.json', json_encode([
    'store' => $settings->storeId,
    'model' => $settings->modelId,
    'tuples' => count($tuples),
    'checks' => array_map(static fn(TupleKey $tuple, bool $allowed): array => [$tuple->user, $tuple->relation, $tuple->object, $allowed], $checks, $answers),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
printf("Store %s, model %s: %d tuples, %d checks of which %d allowed.\n", $settings->storeId, $settings->modelId, count($tuples), count($checks), count(array_filter($answers)));
