<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * The audit log of the cell through the API of audit, which web has no page for, and the operator who may read it, whom
 * no flow of a test makes. It needs the database and OpenFGA of the local stack, which tests/e2e/compose.yaml gives the
 * runner, and the user record of the user's first login.
 */
final class CellAuditLog
{
    public static function grantOperator(string $principalId): void
    {
        IdentityStore::writeTuple(self::tuple($principalId));
    }

    public static function revokeOperator(string $principalId): void
    {
        IdentityStore::deleteTuple(self::tuple($principalId));
    }

    /**
     * The first page of the entries that match the filter, the newest first.
     *
     * @param array<string, string> $filter
     *
     * @return list<array<array-key, mixed>>
     */
    public static function entries(string $accessToken, array $filter): array
    {
        $page = Http::json('GET', sprintf('%s/v1/cell/audit-entries?%s', rtrim(Environment::get('AUDIT_API_URL'), '/'), http_build_query($filter)), ['Authorization: Bearer ' . $accessToken]);

        return array_values(array_filter(is_array($page['items'] ?? null) ? $page['items'] : [], is_array(...)));
    }

    /**
     * @return array{user: string, relation: string, object: string}
     */
    private static function tuple(string $principalId): array
    {
        return ['user' => 'user:' . $principalId, 'relation' => 'operator', 'object' => 'cell:' . Environment::get('CELL_NAMESPACE')];
    }
}
