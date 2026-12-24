<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\AuditLog;

use GardenManager\E2e\Arrival;
use GardenManager\E2e\CellAuditLog;
use GardenManager\E2e\IdentityStore;
use GardenManager\E2e\ProviderTokens;
use GardenManager\E2e\Span;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use GardenManager\E2e\Trace;
use GardenManager\E2e\Traces;
use GardenManager\E2e\TracesUnavailable;

/**
 * The login and the logout of a user in the audit log of the cell, from web through the outbox of identity and Kafka to
 * audit.
 */
final class AuthenticationEntriesTest extends TenancyTestCase
{
    public function testALoginAndALogoutAreOneEntryEachInTheTraceOfTheirRequest(): void
    {
        $user = $this->newUser('Robin Example');
        [$page] = $this->signUp($user);
        $principal = IdentityStore::principalOf(IdentityStore::database(), $user);
        $token = ProviderTokens::accessToken($page);
        CellAuditLog::grantOperator($principal);
        try {
            $filter = ['actor' => 'user:' . $principal, 'resourceType' => 'identity.user'];

            $login = $this->authentications($token, $filter, ['login'])[0];
            self::assertSame([$principal, null, null, null], [$login['resourceId'] ?? null, $login['onBehalfOf'] ?? null, $login['before'] ?? null, $login['after'] ?? null]);
            self::assertIsString($login['traceId'] ?? null);
            self::assertSame('/oidc/callback', $this->requestOfWeb($login['traceId']));

            $this->signOut($page);

            $logout = $this->authentications($token, $filter, ['logout', 'login'])[0];
            self::assertIsString($logout['traceId'] ?? null);
            self::assertSame('/logout', $this->requestOfWeb($logout['traceId']));
            $changes = array_column(CellAuditLog::entries($token, [...$filter, 'kind' => 'change']), 'action');
            self::assertSame(['create'], $changes, 'The record of the user is the only change.');
        } finally {
            CellAuditLog::revokeOperator($principal);
        }
    }

    /**
     * Waits until the log holds as many entries of the kind authentication as $actions, the newest first, and expects
     * them to be $actions.
     *
     * @param array<string, string>  $filter
     * @param non-empty-list<string> $actions
     *
     * @return non-empty-list<array<array-key, mixed>>
     */
    private function authentications(string $accessToken, array $filter, array $actions): array
    {
        $entries = Arrival::await(
            static fn(): ?array => ($found = CellAuditLog::entries($accessToken, [...$filter, 'kind' => 'authentication'])) !== [] && count($found) >= count($actions) ? $found : null,
            static fn(int $seconds): string => sprintf('The audit log of the cell lacks %s of the user after %d s.', implode(' or ', $actions), $seconds),
        );
        self::assertSame($actions, array_column($entries, 'action'));

        return $entries;
    }

    /**
     * The path of the request of web that started the trace.
     */
    private function requestOfWeb(string $traceId): string
    {
        $request = Arrival::await(
            static function () use ($traceId): ?Span {
                try {
                    $trace = Traces::find($traceId);
                } catch (TracesUnavailable) {
                    return null;
                }

                return $trace instanceof Trace ? array_find($trace->spans('web', 'server'), static fn(Span $span): bool => null === $span->parentId) : null;
            },
            static fn(int $seconds): string => sprintf('The trace %s shows no request of web after %d s.', $traceId, $seconds),
        );

        return (string) parse_url((string) $request->tag('url.full'), PHP_URL_PATH);
    }
}
