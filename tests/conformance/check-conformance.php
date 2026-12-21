<?php

declare(strict_types=1);

// Checks the login of web and the token validation of identity and audit against the provider of the profile they run
// with, from a container of the dev base image: `php check-conformance.php <profile>` signs alice in through web, calls
// identity and the audit log of one of her tenants at audit with her access token and with the tokens of the negative
// cases, and the audit log of a tenant that is not hers, which OpenFGA denies her, checks the tokens other profiles left
// in /handover, and leaves her access token and tenant there;
// `php check-conformance.php --other-providers` only checks those tokens. The settings come from the OIDC_* variables
// of the profile; `make test-conformance` runs it.

require '/docker/authentik/api.php';
require '/tests/login/web.php';
require '/tests/conformance/providers.php';

const HANDOVER = '/handover';
const ROUTE_TIMEOUT = 30;
// A tenant of nobody, which the stub tenant statuses of development take for active.
const FOREIGN_TENANT = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

/**
 * Waits until Traefik routes to the recreated web, identity and audit, a moment after they are healthy.
 *
 * @return string what was checked
 */
function waitForRoutes(): string
{
    $urls = [env('APP_URL') . '/health/live', env('API_URL') . '/identity/health/live', env('API_URL') . '/audit/health/live'];
    foreach ($urls as $url) {
        $deadline = microtime(true) + ROUTE_TIMEOUT;
        do {
            try {
                $last = (string) jsonRequest('GET', $url)['status'];
                if ($last === '200') {
                    continue 2;
                }
            } catch (RuntimeException $exception) {
                $last = $exception->getMessage();
            }
            usleep(250_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException(sprintf('Traefik does not route %s within %d s: %s', $url, ROUTE_TIMEOUT, $last));
    }

    return sprintf('Traefik routes %s to the recreated containers', implode(', ', $urls));
}

/**
 * Decodes the claims of a JWS, or null for an opaque token.
 *
 * @return array<mixed>|null
 */
function jwtClaims(string $token): ?array
{
    return substr_count($token, '.') === 2 ? claims($token) : null;
}

/**
 * The first page of the audit log of a tenant at audit.
 *
 * @return array{status: int, type: string, body: array<mixed>}
 */
function auditLog(string $tenant, ?string $accessToken): array
{
    return api('audit', 'GET', sprintf('/v1/tenants/%s/audit-entries', $tenant), $accessToken);
}

/**
 * Expects an answer of auditLog() for $tenant to be a page of its audit log, and returns the number of its entries.
 *
 * @param array{status: int, type: string, body: array<mixed>} $answer
 */
function expectAuditPage(array $answer, string $tenant, string $case): int
{
    $items = $answer['body']['items'] ?? null;
    expect($answer['status'] === 200 && is_array($items) && array_is_list($items) && array_key_exists('next', $answer['body']) && array_key_exists('previous', $answer['body']), sprintf('GET /v1/tenants/%s/audit-entries of audit %s answered %d: %s', $tenant, $case, $answer['status'], json_encode($answer['body'])));

    return count($items);
}

/**
 * Expects identity, and audit for the audit log of $tenant, to answer a request $case with the 401 problem of a
 * missing or refused token; without a tenant only identity is asked, and the expectation fails after it.
 */
function expectRefused(?string $accessToken, string $case, ?string $tenant): void
{
    expectUnauthenticated(identity('GET', '/v1/me', $accessToken), 'GET /v1/me of identity ' . $case);
    expect($tenant !== null, sprintf('audit was not asked %s: alice has no tenant at identity', $case));
    expectUnauthenticated(auditLog($tenant, $accessToken), sprintf('GET /v1/tenants/%s/audit-entries of audit %s', $tenant, $case));
}

/**
 * @param array{status: int, type: string, body: array<mixed>} $answer
 */
function expectUnauthenticated(array $answer, string $request): void
{
    expect($answer['status'] === 401 && $answer['type'] === 'application/problem+json' && ($answer['body']['type'] ?? null) === 'unauthenticated', sprintf('%s answered %d %s: %s', $request, $answer['status'], $answer['type'], json_encode($answer['body'])));
}

/**
 * Expects the userinfo endpoint of the provider that issued the token to answer it, so that a refusal by identity or
 * audit is not one of an expired or broken token.
 */
function expectAnsweredByIssuer(string $userinfoEndpoint, string $accessToken, string $case): void
{
    $answer = jsonRequest('GET', $userinfoEndpoint, headers: ['Authorization: Bearer ' . $accessToken]);
    expect($answer['status'] === 200, sprintf('the provider that issued %s answers its userinfo endpoint with %d', $case, $answer['status']));
}

/**
 * The ids of the active tenants of the principal of the access token, from the first page of its tenants at identity.
 *
 * @return list<string>
 */
function activeTenants(string $accessToken): array
{
    $answer = identity('GET', '/v1/me/tenants', $accessToken);
    $items = $answer['body']['items'] ?? null;
    expect($answer['status'] === 200 && is_array($items), sprintf('GET /v1/me/tenants answered %d: %s', $answer['status'], json_encode($answer['body'])));
    $tenants = [];
    foreach ($items as $item) {
        if (is_array($item) && ($item['status'] ?? null) === 'active' && is_string($item['id'] ?? null)) {
            $tenants[] = $item['id'];
        }
    }

    return $tenants;
}

/**
 * Expects identity and audit to refuse every access token in HANDOVER that a provider with another issuer issued, and
 * to accept one its own provider issued, when a profile left one.
 *
 * @return string what was checked
 */
function checkOtherProviders(): string
{
    $refused = [];
    $accepted = false;
    foreach (glob(HANDOVER . '/*.json') ?: [] as $file) {
        $token = json_decode((string) file_get_contents($file), true);
        expect(is_array($token) && is_string($token['issuer'] ?? null) && is_string($token['userinfo'] ?? null) && is_string($token['access_token'] ?? null) && is_string($token['tenant'] ?? null), sprintf('%s is not a token of the check', $file));
        $case = sprintf('with an access token of %s', $token['issuer']);
        expectAnsweredByIssuer($token['userinfo'], $token['access_token'], $case);
        if ($token['issuer'] === env('OIDC_ISSUER')) {
            $answer = identity('GET', '/v1/me', $token['access_token']);
            expect($answer['status'] === 200, sprintf('GET /v1/me of identity %s, the issuer it is set up for, answered %d: %s', $case, $answer['status'], json_encode($answer['body'])));
            expectAuditPage(auditLog($token['tenant'], $token['access_token']), $token['tenant'], $case . ', the issuer it is set up for,');
            $accepted = true;
            continue;
        }
        expectRefused($token['access_token'], $case, $token['tenant']);
        $refused[] = $token['issuer'];
    }
    if ($refused === []) {
        return 'n/a: no profile with another issuer left a token in this run';
    }

    return sprintf(
        'identity and audit, set up for %s, refuse the access tokens of alice that %s issued, which their providers still answer%s',
        env('OIDC_ISSUER'),
        implode(' and ', $refused),
        $accepted ? ', and accept the one of their own provider' : '',
    );
}

/**
 * @param array<string, Closure(): string> $checks
 */
function run(array $checks): int
{
    $failures = 0;
    foreach ($checks as $name => $check) {
        try {
            printf("ok    %s: %s\n", $name, $check());
        } catch (Throwable $exception) {
            printf("FAIL  %s: %s\n", $name, $exception->getMessage());
            ++$failures;
        }
    }

    return $failures;
}

$profile = $argv[1] ?? '';
if ($profile === '--other-providers') {
    printf("== other providers, identity and audit set up for %s\n", env('OIDC_ISSUER'));
    $failures = run(['routes' => waitForRoutes(...), 'other providers' => checkOtherProviders(...)]);
    exit($failures > 0 ? 1 : 0);
}

printf("== profile %s: %s with %s, subject claim %s\n", $profile, env('OIDC_ISSUER'), env('OIDC_ACCESS_TOKEN_HANDLER'), env('OIDC_SUBJECT_CLAIM'));
$provider = provider($profile);
$handler = env('OIDC_ACCESS_TOKEN_HANDLER');
$valkey = new Redis();
$valkey->connect(env('VALKEY_HOST'));
/** @var list<Login> $logins */
$logins = [];
$tenant = null;
$lastLogin = static function () use (&$logins): Login {
    $login = $logins[1] ?? $logins[0] ?? null;
    expect($login instanceof Login, 'no login succeeded');

    return $login;
};
$herTenant = static function () use (&$tenant): string {
    expect(is_string($tenant), 'alice has no tenant at identity');

    return $tenant;
};

$checks = [
    'routes' => waitForRoutes(...),
    'discovery' => static function () use ($provider): string {
        $document = discovery();
        expect(($document['issuer'] ?? null) === env('OIDC_ISSUER'), sprintf('the discovery document announces the issuer %s, not %s', json_encode($document['issuer'] ?? null), env('OIDC_ISSUER')));
        $provider->prepare();

        return sprintf('the discovery document at %s announces the issuer %s exactly', env('OIDC_DISCOVERY_URL'), env('OIDC_ISSUER'));
    },
    'login' => static function () use ($provider, $valkey, &$logins): string {
        $logins[] = $login = loginToWeb($valkey, text(discovery(), 'authorization_endpoint'), $provider->signIn(...), $provider->subject(), $provider->displayName());

        return sprintf('alice goes from the landing page to the authorization endpoint with an S256 code challenge and back to the page the login lands on with the name %s; the session carries the principal id %s, UUIDv5 of the %s %s in CELL_NAMESPACE, and no token is in a cookie, the HTML or the session payload', $provider->displayName(), $login->principalId, env('OIDC_SUBJECT_CLAIM'), $provider->subject());
    },
    'second login' => static function () use ($provider, $valkey, &$logins): string {
        $first = $logins[0] ?? null;
        expect($first instanceof Login, 'the first login failed');
        $logins[] = $second = loginToWeb($valkey, text(discovery(), 'authorization_endpoint'), $provider->signIn(...), $provider->subject(), $provider->displayName());
        expect($first->sessionId !== $second->sessionId, 'both logins have the same session');
        expect($first->principalId === $second->principalId, sprintf('the principal id changed from %s to %s', $first->principalId, $second->principalId));

        return sprintf('a second login gets another session and the same principal id %s', $second->principalId);
    },
    'identity' => static function () use ($provider, $lastLogin): string {
        $login = $lastLogin();
        $accessToken = (string) $login->tokens['access_token'];
        $expected = ['principalId' => $login->principalId, 'displayName' => $provider->displayName(), 'email' => $provider->email()];
        foreach ([['GET', '/v1/me'], ['POST', '/v1/me/session'], ['GET', '/v1/me']] as [$method, $path]) {
            $answer = identity($method, $path, $accessToken);
            expect($answer['status'] === 200 && $answer['body'] === $expected, sprintf('%s %s answered %d: %s', $method, $path, $answer['status'], json_encode($answer['body'])));
        }

        return sprintf('with the %s access token web stored, GET /v1/me and the login hook answer the record web created at login: %s', jwtClaims($accessToken) === null ? 'opaque' : 'JWT', json_encode($expected));
    },
    'tenant' => static function () use ($provider, $lastLogin, &$tenant): string {
        $accessToken = (string) $lastLogin()->tokens['access_token'];
        $tenants = activeTenants($accessToken);
        if ($tenants !== []) {
            $tenant = $tenants[0];

            return sprintf('GET /v1/me/tenants of identity lists the active tenant %s of alice', $tenant);
        }
        $answer = identity('POST', '/v1/me/sign-up', $provider->tokenWithVerifiedEmail());
        expect($answer['status'] === 200, sprintf('POST /v1/me/sign-up with a token whose email the provider verified answered %d, and the check needs a cell with self sign-up: %s', $answer['status'], json_encode($answer['body'])));
        $tenants = activeTenants($accessToken);
        expect($tenants !== [], 'GET /v1/me/tenants of identity lists no active tenant of alice after her sign-up');
        $tenant = $tenants[0];

        return sprintf('alice, without a tenant after the login, signs up through identity with an access token whose email the provider verified, and GET /v1/me/tenants then lists her active tenant %s', $tenant);
    },
    'audit' => static function () use ($lastLogin, $herTenant): string {
        $accessToken = (string) $lastLogin()->tokens['access_token'];
        $entries = expectAuditPage(auditLog($herTenant(), $accessToken), $herTenant(), 'with the access token web stored');

        return sprintf('with the access token web stored, GET /v1/tenants/%s/audit-entries of audit answers a page of %d entries of her tenant', $herTenant(), $entries);
    },
    'another tenant' => static function () use ($lastLogin): string {
        $answer = auditLog(FOREIGN_TENANT, (string) $lastLogin()->tokens['access_token']);
        expect($answer['status'] === 403 && $answer['type'] === 'application/problem+json' && ($answer['body']['type'] ?? null) === 'tenant-access-revoked', sprintf('GET /v1/tenants/%s/audit-entries of audit, a tenant that is not hers, answered %d %s: %s', FOREIGN_TENANT, $answer['status'], $answer['type'], json_encode($answer['body'])));

        return sprintf('with the same token, GET /v1/tenants/%s/audit-entries of audit, a tenant that is not hers, answers the 403 tenant-access-revoked problem of the membership gate', FOREIGN_TENANT);
    },
    'no token' => static function () use (&$tenant): string {
        foreach (['without a token' => null, 'with a string that is no token' => 'not-a-token'] as $case => $token) {
            expectRefused($token, $case, $tenant);
        }

        return 'without a token, or with a string that is no token, identity and audit answer a 401 problem';
    },
    'expired token' => static function () use ($provider, $lastLogin, &$tenant): string {
        $principalId = $lastLogin()->principalId;
        $token = $provider->expiringToken();
        $before = identity('GET', '/v1/me', $token->accessToken);
        $log = is_string($tenant) ? auditLog($tenant, $token->accessToken) : null;
        expect(time() < $token->expiresAt, 'the token expired before identity and audit were asked');
        expect($before['status'] === 200 && ($before['body']['principalId'] ?? null) === $principalId, sprintf('before it expired GET /v1/me of identity answered %d: %s', $before['status'], json_encode($before['body'])));
        if (is_string($tenant) && $log !== null) {
            expectAuditPage($log, $tenant, 'before it expired');
        }
        sleep(max(0, $token->expiresAt - time()) + 2);
        expectRefused($token->accessToken, 'with an expired access token', $tenant);

        return 'identity and audit accept an access token of alice until it expires, then answer a 401 problem';
    },
    'another issuer' => static function () use ($provider, $handler, &$tenant): string {
        if ($handler === 'oidc_user_info') {
            return 'n/a: oidc_user_info checks no issuer (ADR-020)';
        }
        $token = $provider->tokenOfAnotherIssuer();
        expect($token !== null, 'the provider of the profile gives no token of another issuer');
        $issuer = jwtClaims($token)['iss'] ?? null;
        expect(is_string($issuer) && $issuer !== env('OIDC_ISSUER'), sprintf('the token carries the issuer %s', json_encode($issuer)));
        expectAnsweredByIssuer(text(discovery(), 'userinfo_endpoint'), $token, 'the token of another issuer');
        expectRefused($token, 'with a token of the issuer ' . $issuer, $tenant);

        return sprintf('identity and audit refuse an access token of alice that the provider signed with the issuer %s', $issuer);
    },
    'another client' => static function () use ($provider, $handler, &$tenant): string {
        if ($handler === 'oidc_user_info') {
            return 'n/a: oidc_user_info checks no audience (ADR-020)';
        }
        $token = $provider->tokenOfAnotherClient();
        expect($token !== null, 'the provider of the profile gives no token of another client');
        $claims = jwtClaims($token) ?? [];
        $accepted = array_map(trim(...), explode(',', env('OIDC_AUDIENCES')));
        $audiences = (array) ($claims['aud'] ?? []);
        expect(array_intersect($audiences, $accepted) === [], sprintf('the token names the accepted audiences %s', json_encode($audiences)));
        expectAnsweredByIssuer(text(discovery(), 'userinfo_endpoint'), $token, 'the token of another client');
        expectRefused($token, 'with a token of another client', $tenant);

        return sprintf('identity and audit refuse an access token of alice for %s, outside OIDC_AUDIENCES', json_encode($audiences));
    },
    'other providers' => static function () use ($profile, $lastLogin, $herTenant): string {
        $checked = checkOtherProviders();
        $handover = ['issuer' => env('OIDC_ISSUER'), 'userinfo' => text(discovery(), 'userinfo_endpoint'), 'access_token' => $lastLogin()->tokens['access_token'], 'tenant' => $herTenant()];
        expect(file_put_contents(sprintf('%s/%s.json', HANDOVER, $profile), json_encode($handover, JSON_THROW_ON_ERROR)) !== false, 'the access token could not be left for the other profiles');

        return $checked;
    },
];

$failures = run($checks);

try {
    $provider->cleanUp();
} catch (Throwable $exception) {
    printf("FAIL  clean up: %s\n", $exception->getMessage());
    ++$failures;
}
foreach ($logins as $login) {
    $valkey->del(SESSION_PREFIX . $login->sessionId, TOKEN_PREFIX . $login->sessionId);
}

if ($failures > 0) {
    printf("== profile %s: %d check(s) failed\n", $profile, $failures);
    exit(1);
}
printf("== profile %s: all checks passed\n", $profile);
