<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Stores a membership of the member role, which no flow of the stack creates yet, as identity would: its row as the
 * app role of identity inside the tenant, and its tuple in OpenFGA. It needs the database and OpenFGA of the local
 * stack, which tests/e2e/compose.yaml gives the runner, and the user record of the user's first login.
 */
final class StoredMemberships
{
    public static function member(string $tenantId, NewUser $user): void
    {
        $database = IdentityStore::database();
        $principalId = IdentityStore::principalOf($database, $user);

        $database->beginTransaction();
        IdentityStore::run($database, "SELECT set_config('app.tenant_id', ?, true)", [IdentityStore::uuid($tenantId)]);
        IdentityStore::run($database, "INSERT INTO membership (tenant_id, id, user_id, role, created_at) VALUES (?, ?, ?, 'member', now())", [IdentityStore::uuid($tenantId), IdentityStore::newId(), $principalId]);
        $database->commit();

        IdentityStore::writeTuple(['user' => 'user:' . $principalId, 'relation' => 'member', 'object' => 'tenant:' . $tenantId]);
    }
}
