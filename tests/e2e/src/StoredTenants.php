<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Tenants whose provisioning no workflow runs, so that a test sees what lasts a few seconds otherwise: the row alone, as
 * the app role of identity stores it. It needs the database of the local stack, which tests/e2e/compose.yaml gives the
 * runner, and the user record of the user's first login.
 */
final class StoredTenants
{
    /**
     * Stores a tenant that is being set up in the personal organization of the user; returns its id in RFC 4122 form.
     */
    public static function pending(NewUser $user, string $name): string
    {
        $database = IdentityStore::database();
        $principalId = IdentityStore::principalOf($database, $user);
        $id = IdentityStore::newId();
        IdentityStore::run(
            $database,
            "INSERT INTO tenant (tenant_id, organization_id, name, founder_id, workflow_run, run_started_at, status, created_at, updated_at) SELECT ?, id, ?, ?, ?, now(), 'provisioning', now(), now() FROM organization WHERE personal_principal_id = ?",
            [$id, $name, $principalId, IdentityStore::newId(), $principalId],
        );

        return $id;
    }

    /**
     * Ends the provisioning of the tenant as failed.
     */
    public static function fail(string $id): void
    {
        $database = IdentityStore::database();
        $database->beginTransaction();
        IdentityStore::run($database, "SELECT set_config('app.tenant_id', ?, true)", [$id]);
        $changed = IdentityStore::run($database, "UPDATE tenant SET status = 'failed', run_ended_at = now() WHERE tenant_id = ?", [$id])->rowCount();
        $database->commit();
        if (1 !== $changed) {
            throw new \RuntimeException(sprintf('identity has no tenant %s.', $id));
        }
    }
}
