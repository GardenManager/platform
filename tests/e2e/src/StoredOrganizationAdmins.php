<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Makes a user an admin of an organization and takes it back, which web has no screen for, as identity would: the row
 * as the app role of identity outside any tenant and its tuple in OpenFGA, and on revocation the tuple first, then the
 * row. It needs the database and OpenFGA of the local stack, which tests/e2e/compose.yaml gives the runner, and the
 * user record of the user's first login.
 */
final class StoredOrganizationAdmins
{
    public static function grant(string $organizationId, NewUser $user): void
    {
        $database = IdentityStore::database();
        $principalId = IdentityStore::principalOf($database, $user);

        IdentityStore::run($database, 'INSERT INTO organization_admin (id, organization_id, user_id, created_at) VALUES (?, ?, ?, now())', [IdentityStore::newId(), IdentityStore::uuid($organizationId), $principalId]);

        IdentityStore::writeTuple(self::tuple($organizationId, $principalId));
    }

    public static function revoke(string $organizationId, NewUser $user): void
    {
        $database = IdentityStore::database();
        $principalId = IdentityStore::principalOf($database, $user);

        IdentityStore::deleteTuple(self::tuple($organizationId, $principalId));
        $removed = IdentityStore::run($database, 'DELETE FROM organization_admin WHERE organization_id = ? AND user_id = ?', [IdentityStore::uuid($organizationId), $principalId])->rowCount();
        if (1 !== $removed) {
            throw new \RuntimeException(sprintf('%s was no admin of the organization %s.', $user->username(), $organizationId));
        }
    }

    /**
     * @return array{user: string, relation: string, object: string}
     */
    private static function tuple(string $organizationId, string $principalId): array
    {
        return ['user' => 'user:' . $principalId, 'relation' => 'admin', 'object' => 'organization:' . $organizationId];
    }
}
