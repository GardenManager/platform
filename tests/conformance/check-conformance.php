<?php

declare(strict_types=1);

// Checks the login of web and the token validation of identity and audit against the provider of the profile they run
// with, from a container of the dev base image: `php check-conformance.php <profile>` signs alice in through web, calls
// identity and the audit log of one of her tenants at audit with her access token and with the tokens of the negative
// cases, and the audit log of a tenant that is not hers, which OpenFGA denies her, checks the tokens other profiles left
// in /handover, and leaves her access token and tenant there;
// `php check-conformance.php --map-groups` creates two groups in the tenant left there and leaves the mappings of the group
// claim to them for identity, which `php check-conformance.php --group-claim <profile>` then checks and
// `php check-conformance.php --delete-groups <profile>` deletes;
// it also calls both as a service, with service-call.php;
// `php check-conformance.php --other-providers` only checks those tokens. The settings come from the OIDC_* variables
// of the profile; `make test-conformance` runs it.

require '/docker/authentik/api.php';
require '/tests/login/web.php';
require '/tests/conformance/providers.php';
require '/tests/conformance/service-call.php';

const HANDOVER = '/handover';
const ROUTE_TIMEOUT = 30;
const MAPPINGS = HANDOVER . '/group-claim-mappings';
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
 * @param array{status: int, type: string, body: array<mixed>} $answer
 */
function expectForbidden(array $answer, string $type): void
{
    expect($answer['status'] === 403 && ($answer['body']['type'] ?? null) === $type, sprintf('the request answered %d instead of the 403 %s: %s', $answer['status'], $type, json_encode($answer['body'])));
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
 * A request to identity with a JSON body and an access token.
 *
 * @param array<mixed>|null $body
 *
 * @return array<mixed> the JSON of the answer
 */
function change(string $method, string $path, string $accessToken, int $status, ?array $body = null): array
{
    $answer = jsonRequest($method, env('API_URL') . '/identity' . $path, $body, ['Authorization: Bearer ' . $accessToken, 'Idempotency-Key: ' . bin2hex(random_bytes(16))]);
    expect($answer['status'] === $status, sprintf('%s %s answered %d: %s', $method, $path, $answer['status'], json_encode($answer['body'])));

    return $answer['body'];
}

/**
 * @return array{string, string} the tenant of alice and her access token that the profile left
 */
function leftBy(string $profile): array
{
    $left = json_decode((string) file_get_contents(sprintf('%s/%s.json', HANDOVER, $profile)), true);
    expect(is_array($left), 'the profile left no access token and tenant');

    return [text($left, 'tenant'), text($left, 'access_token')];
}

/**
 * Deletes the groups of the mappings that mapGroups() left, and the mappings.
 */
function deleteGroups(string $profile): string
{
    if (!is_file(MAPPINGS)) {
        return 'no group was created';
    }
    [$tenant, $accessToken] = leftBy($profile);
    $mappings = json_decode((string) file_get_contents(MAPPINGS), true);
    unlink(MAPPINGS);
    $failures = [];
    foreach (is_array($mappings) ? $mappings : [] as $mapping) {
        try {
            change('DELETE', sprintf('/v1/tenants/%s/groups/%s?confirm=true', $tenant, text(is_array($mapping) ? $mapping : [], 'group')), $accessToken, 204);
        } catch (RuntimeException $exception) {
            $failures[] = $exception->getMessage();
        }
    }
    expect($failures === [], implode('; ', $failures));

    return 'the groups of the check are deleted';
}

/**
 * Creates two groups in the tenant of alice with the access token the profile left, and leaves the mappings of
 * GROUP_VALUE to both.
 */
function mapGroups(string $profile): string
{
    [$tenant, $accessToken] = leftBy($profile);
    $mappings = [];
    foreach (['by claim', 'by hand'] as $name) {
        $group = change('POST', sprintf('/v1/tenants/%s/groups', $tenant), $accessToken, 201, ['name' => sprintf('Conformance %s %s', bin2hex(random_bytes(4)), $name), 'description' => '']);
        $mappings[] = ['value' => GROUP_VALUE, 'tenant' => $tenant, 'group' => text($group, 'id')];
        expect(file_put_contents(MAPPINGS, json_encode($mappings, JSON_THROW_ON_ERROR)) !== false, 'the mappings could not be left for identity');
    }

    return sprintf('alice created two groups in her tenant %s, to which identity maps %s', $tenant, GROUP_VALUE);
}

/**
 * The origin of the one member of a group, or null for a group without members.
 */
function originOf(string $tenant, string $group, string $principalId, string $accessToken): ?string
{
    $members = change('GET', sprintf('/v1/tenants/%s/groups/%s/members', $tenant, $group), $accessToken, 200)['items'] ?? null;
    expect(is_array($members), 'the members of the group are no list');
    if ($members === []) {
        return null;
    }
    $member = $members[0] ?? null;
    expect(count($members) === 1 && is_array($member) && ($member['userId'] ?? null) === $principalId, sprintf('the group has other members than alice: %s', json_encode($members)));

    return text($member, 'origin');
}

/**
 * Logs alice in through web with and without GROUP_VALUE in her claim and checks her two groups after each login.
 */
function checkGroupClaim(Provider $provider, Redis $valkey): string
{
    $mappings = json_decode((string) file_get_contents(MAPPINGS), true);
    expect(is_array($mappings) && is_array($mappings[0] ?? null) && is_array($mappings[1] ?? null), 'no mappings were left');
    [$tenant, $byClaim, $byHand] = [text($mappings[0], 'tenant'), text($mappings[0], 'group'), text($mappings[1], 'group')];
    $origins = [];
    foreach ([true, false] as $held) {
        $provider->claimGroup($held);
        $login = loginToWeb($valkey, text(discovery(), 'authorization_endpoint'), $provider->signIn(...), $provider->subject(), $provider->displayName());
        $accessToken = (string) $login->tokens['access_token'];
        $valkey->del(SESSION_PREFIX . $login->sessionId, TOKEN_PREFIX . $login->sessionId);
        $origins[] = array_map(static fn(string $group): ?string => originOf($tenant, $group, $login->principalId, $accessToken), [$byClaim, $byHand]);
        if ($held) {
            change('PUT', sprintf('/v1/tenants/%s/groups/%s/members/%s', $tenant, $byHand, $login->principalId), $accessToken, 204);
        }
    }
    expect($origins === [['claim', 'claim'], [null, 'manual']], sprintf('the origins of alice in her groups after each login are %s', json_encode($origins)));

    return sprintf('a login of alice with %s in the claim groups puts her into both groups, and one without it takes her out of the first and leaves her in the second, to which she was added by hand', GROUP_VALUE);
}

/**
 * The authentication events of the cell for a principal in the outbox of identity, in their order, which keeps them while
 * no relay runs.
 *
 * @return list<string> their payloads
 */
function authenticationEvents(PDO $identity, string $principalId): array
{
    $rows = $identity->prepare("SELECT payload FROM outbox WHERE type = 'audit.cell-authentication.recorded.v1' AND payload->'data'->>'userId' = ? ORDER BY position");
    $rows->execute([$principalId]);

    return $rows->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Signs alice in, lets her tokens be refreshed and logs her out, and expects identity to have recorded one login, nothing
 * for the refresh and one logout. The name that identity holds of her is changed before the refresh, so that the renewal
 * of her record shows.
 */
function checkRecordedAuthentication(Provider $provider, Redis $valkey): string
{
    $identity = new PDO(env('IDENTITY_DATABASE_URL'), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $signIn = static fn(): Login => loginToWeb($valkey, text(discovery(), 'authorization_endpoint'), $provider->signIn(...), $provider->subject(), $provider->displayName());
    $principalId = uuid5(env('CELL_NAMESPACE'), $provider->subject());
    $seen = count(authenticationEvents($identity, $principalId));
    $recorded = static fn(): array => array_slice(authenticationEvents($identity, $principalId), $seen);
    $actions = static fn(): array => array_map(static fn(string $payload): mixed => json_decode($payload, true)['data']['action'] ?? null, $recorded());

    $login = $signIn();
    expect($actions() === ['login'], sprintf('after a login of web identity recorded %s', json_encode($actions())));

    $identity->prepare("UPDATE app_user SET display_name = 'Not renewed' WHERE principal_id = ?")->execute([$principalId]);
    changeTokens($valkey, $login->sessionId, ['access_token_expires_at' => time() - 1]);
    landedPage($login->browser, env('APP_URL'), '/');
    $accessToken = (string) storedTokens($valkey, $login->sessionId)['access_token'];
    expect($accessToken !== $login->tokens['access_token'], 'the tokens were not refreshed');
    // web renews the session at identity after it sent the page.
    $deadline = time() + 10;
    do {
        $name = identity('GET', '/v1/me', $accessToken)['body']['displayName'] ?? null;
    } while ($name !== $provider->displayName() && time() < $deadline && usleep(200_000) === null);
    expect($name === $provider->displayName(), 'identity did not renew the record of alice within 10 s of the refresh');
    expect($actions() === ['login'], sprintf('after a refresh of the tokens identity had recorded %s', json_encode($actions())));

    logOut($login, env('APP_URL'));
    expect($actions() === ['login', 'logout'], sprintf('after a login, a refresh and a logout identity had recorded %s', json_encode($actions())));
    foreach ($recorded() as $payload) {
        $event = json_decode($payload, true);
        expect(($event['actor'] ?? null) === 'user:' . $principalId && !isset($event['tenant']), sprintf('the event names another actor than alice, or a tenant: %s', $payload));
        expect(array_keys($event['data']) === ['action', 'userId'], sprintf('the event holds more than the action and the user: %s', $payload));
        foreach ([$provider->displayName(), $provider->email()] as $personal) {
            expect($personal === null || !str_contains($payload, $personal), sprintf('the event holds the name or the email of alice: %s', $payload));
        }
    }

    return 'a login of web is one event of the audit log of the cell with alice as the actor, a refresh of the tokens, after which identity renewed her record, none, and her logout one more; none holds her name or email';
}

/**
 * Submits the logout form of the user menu.
 *
 * @return array{status: int, location: string|null, cookies: list<string>, body: string}
 */
function logOut(Login $login, string $app): array
{
    $page = landedPage($login->browser, $app, '/')['body'];
    expect(preg_match('#<form id="shell-sign-out" method="post" action="(/[^"]*)"[^>]*>\s*<input type="hidden" name="([^"]+)" value="([^"]+)">#', $page, $form) === 1, 'the user menu has no form that logs out');

    return $login->browser->post($app . $form[1], [$form[2] => $form[3]], $app);
}

/**
 * Signs alice in once more, logs her out through the user menu of web and follows the browser to the provider and back.
 * Before the logout the provider answers a new authorization request without a login, after it no more.
 */
function checkLogout(Provider $provider, Redis $valkey): string
{
    $app = env('APP_URL');
    $discovery = discovery();
    $login = loginToWeb($valkey, text($discovery, 'authorization_endpoint'), $provider->signIn(...), $provider->subject(), $provider->displayName());
    $authorizationRequest = static function (Browser $browser) use ($app, $discovery): string {
        $page = $browser->get($app . '/');
        expect($page['status'] === 302 && str_starts_with((string) $page['location'], text($discovery, 'authorization_endpoint') . '?'), sprintf('without a login the landing page answered %d to %s', $page['status'], $page['location'] ?? 'nowhere'));

        return (string) $page['location'];
    };
    expect(!$provider->asksForLogin($authorizationRequest(new Browser())), 'the provider keeps no session of alice after her login, so the check would show nothing');

    $refused = $login->browser->post($app . '/logout', [], $app);
    expect($refused['status'] === 403, sprintf('a logout without a CSRF token answered %d', $refused['status']));
    expect($valkey->exists(SESSION_PREFIX . $login->sessionId, TOKEN_PREFIX . $login->sessionId) === 2, 'a logout without a CSRF token ended the session');

    $refreshToken = (string) storedTokens($valkey, $login->sessionId)['refresh_token'];
    $logout = logOut($login, $app);
    expect($logout['status'] === 303 && str_starts_with((string) $logout['location'], text($discovery, 'end_session_endpoint') . '?'), sprintf('the logout answered %d to %s', $logout['status'], strtok($logout['location'] ?? 'nowhere', '?')));
    expect(preg_match('/^' . SESSION_COOKIE . '=deleted;.* Max-Age=0;/i', implode("\n", array_filter($logout['cookies'], static fn(string $cookie): bool => str_starts_with($cookie, SESSION_COOKIE . '=')))) === 1, sprintf('the logout did not expire the session cookie: %s', implode(' | ', $logout['cookies'])));
    expect($valkey->exists(SESSION_PREFIX . $login->sessionId, TOKEN_PREFIX . $login->sessionId) === 0, 'the session or its tokens outlived the logout');

    $back = $provider->endSession((string) $logout['location']);
    expect(str_starts_with($back, $app . '/signed-out?'), sprintf('the provider led back to %s', $back));
    $signedOut = $login->browser->get($back);
    expect($signedOut['status'] === 200 && str_contains($signedOut['body'], 'data-test="signed-out"'), sprintf('the signed-out page answered %d to %s', $signedOut['status'], $signedOut['location'] ?? 'nowhere'));
    expect($provider->asksForLogin($authorizationRequest($login->browser)), 'after the logout the provider signs alice in again without a login');

    $refresh = new Client('')->request('POST', text($discovery, 'token_endpoint'), http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]), [
        'Authorization: Basic ' . base64_encode(env('OIDC_CLIENT_ID') . ':' . env('WEB_OIDC_CLIENT_SECRET')),
        'Content-Type: application/x-www-form-urlencoded',
    ]);
    expect($refresh['status'] >= 400 && $refresh['status'] < 500, sprintf('the provider answered a refresh after the logout with %d', $refresh['status']));

    return 'the logout of the user menu needs its CSRF token, ends the session with its tokens and its cookie, leads through the end-session endpoint to the signed-out page, revokes the refresh token, and the next protected page asks alice to sign in, which it did not before the logout';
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

if ($profile === '--map-groups') {
    exit(run(['groups' => static fn(): string => mapGroups($argv[2] ?? '')]) > 0 ? 1 : 0);
}
if ($profile === '--delete-groups') {
    exit(run(['deleted groups' => static fn(): string => deleteGroups($argv[2] ?? '')]) > 0 ? 1 : 0);
}
if ($profile === '--group-claim') {
    printf("== profile %s: identity follows the claim groups\n", $argv[2] ?? '');
    $provider = provider($argv[2] ?? '');
    $valkey = new Redis();
    $valkey->connect(env('VALKEY_HOST'));
    $failures = run([
        'routes' => waitForRoutes(...),
        'group claim' => static fn(): string => checkGroupClaim($provider, $valkey),
        'clean up' => static function () use ($provider): string {
            $provider->cleanUp();

            return 'nothing of the check is left at the provider';
        },
    ]);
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
    'refresh' => static function () use ($valkey, &$logins): string {
        expect(($logins[0] ?? null) instanceof Login, 'the first login failed');

        return checkRefresh($valkey, $logins[0]);
    },
    'refused refresh' => static function () use ($valkey, &$logins): string {
        expect(($logins[0] ?? null) instanceof Login, 'the first login failed');

        return checkRefusedRefresh($valkey, $logins[0], text(discovery(), 'authorization_endpoint'));
    },
    'logout' => static fn(): string => checkLogout($provider, $valkey),
    'recorded authentication' => static fn(): string => checkRecordedAuthentication($provider, $valkey),
    'identity' => static function () use ($provider, $lastLogin): string {
        $login = $lastLogin();
        $accessToken = (string) $login->tokens['access_token'];
        $expected = ['principalId' => $login->principalId, 'displayName' => $provider->displayName(), 'email' => $provider->email()];
        foreach ([['GET', '/v1/me'], ['PUT', '/v1/me/session'], ['GET', '/v1/me']] as [$method, $path]) {
            $answer = identity($method, $path, $accessToken);
            expect($answer['status'] === 200 && $answer['body'] === $expected, sprintf('%s %s answered %d: %s', $method, $path, $answer['status'], json_encode($answer['body'])));
        }

        return sprintf('with the %s access token web stored, GET /v1/me and the renewal of the session, PUT /v1/me/session, answer the record web created at login: %s', jwtClaims($accessToken) === null ? 'opaque' : 'JWT', json_encode($expected));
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
        $deadline = microtime(true) + 60;
        while (($tenants = activeTenants($accessToken)) === [] && microtime(true) < $deadline) {
            usleep(500_000);
        }
        expect($tenants !== [], 'GET /v1/me/tenants of identity lists no active tenant of alice 60 s after her sign-up');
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
    'service' => static function () use ($provider, $valkey): string {
        $credentials = $provider->serviceClient();
        $token = serviceToken($credentials, $valkey);
        expect(jwtClaims($token) !== null, 'the access token of the service is no JWT');
        $catalog = callAsService($credentials, 'identity', 'permissions');
        expect($catalog['status'] === 200, sprintf('GET /v1/permissions of identity with the token of service:audit answered %d: %s', $catalog['status'], json_encode($catalog['body'])));
        // Nobody but the operator holds the permission, so only an authenticated principal gets this far.
        $log = callAsService($credentials, 'audit', 'cell/audit-entries');
        expect($log['status'] === 403 && ($log['body']['type'] ?? null) === 'permission-denied', sprintf('GET /v1/cell/audit-entries of audit with the token of service:audit answered %d: %s', $log['status'], json_encode($log['body'])));
        expectForbidden(identity('GET', '/v1/me', $token), 'not-a-user');
        expect(serviceToken($credentials) === $token, 'another process of the service got another token');

        return sprintf('the client %s gets a JWT with the client credentials grant, which its processes share; identity answers it as a service without a user, and audit refuses it a permission, not the token', $credentials->clientId);
    },
    'service for another audience' => static function () use ($provider, $valkey): string {
        $token = serviceToken($provider->serviceClientOfAnotherAudience(), $valkey);
        $audience = jwtClaims($token)['aud'] ?? null;
        expectUnauthenticated(identity('GET', '/v1/permissions', $token), 'GET /v1/permissions of identity with a service token of another audience');
        expectUnauthenticated(api('audit', 'GET', '/v1/cell/audit-entries', $token), 'GET /v1/cell/audit-entries of audit with a service token of another audience');

        return sprintf('identity and audit refuse a token of the client credentials grant for the audience %s', json_encode($audience));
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
