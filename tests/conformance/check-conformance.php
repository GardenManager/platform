<?php

declare(strict_types=1);

// Checks the login of web and the token validation of identity against the provider of the profile they run with,
// from a container of the dev base image: `php check-conformance.php <profile>` signs alice in through web, calls
// identity with her access token and with the tokens of the negative cases, checks the tokens other profiles left in
// /handover, and leaves her access token there; `php check-conformance.php --other-providers` only checks those
// tokens. The settings come from the OIDC_* variables of the profile; `make test-conformance` runs it.

require '/docker/authentik/api.php';
require '/tests/login/web.php';
require '/tests/conformance/providers.php';

const HANDOVER = '/handover';
const ROUTE_TIMEOUT = 30;

/**
 * Waits until Traefik routes to the recreated web and identity, a moment after they are healthy.
 *
 * @return string what was checked
 */
function waitForRoutes(): string
{
    $urls = [env('APP_URL') . '/health/live', env('API_URL') . '/identity/health/live'];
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

    return sprintf('Traefik routes %s to the recreated containers', implode(' and ', $urls));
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
 * Expects identity to refuse the access token with the 401 problem of a refused token.
 */
function expectRefused(string $accessToken, string $case): void
{
    $answer = identity('GET', '/v1/me', $accessToken);
    expect($answer['status'] === 401 && $answer['type'] === 'application/problem+json' && ($answer['body']['type'] ?? null) === 'unauthenticated', sprintf('GET /v1/me with %s answered %d %s: %s', $case, $answer['status'], $answer['type'], json_encode($answer['body'])));
}

/**
 * Expects the userinfo endpoint of the provider that issued the token to answer it, so that a refusal by identity is
 * not one of an expired or broken token.
 */
function expectAnsweredByIssuer(string $userinfoEndpoint, string $accessToken, string $case): void
{
    $answer = jsonRequest('GET', $userinfoEndpoint, headers: ['Authorization: Bearer ' . $accessToken]);
    expect($answer['status'] === 200, sprintf('the provider that issued %s answers its userinfo endpoint with %d', $case, $answer['status']));
}

/**
 * Expects identity to refuse every access token in HANDOVER that a provider with another issuer issued, and to accept
 * one its own provider issued, when a profile left one.
 *
 * @return string what was checked
 */
function checkOtherProviders(): string
{
    $refused = [];
    $accepted = false;
    foreach (glob(HANDOVER . '/*.json') ?: [] as $file) {
        $token = json_decode((string) file_get_contents($file), true);
        expect(is_array($token) && is_string($token['issuer'] ?? null) && is_string($token['userinfo'] ?? null) && is_string($token['access_token'] ?? null), sprintf('%s is not a token of the check', $file));
        $case = sprintf('an access token of %s', $token['issuer']);
        expectAnsweredByIssuer($token['userinfo'], $token['access_token'], $case);
        if ($token['issuer'] === env('OIDC_ISSUER')) {
            $answer = identity('GET', '/v1/me', $token['access_token']);
            expect($answer['status'] === 200, sprintf('GET /v1/me with %s, the issuer identity is set up for, answered %d: %s', $case, $answer['status'], json_encode($answer['body'])));
            $accepted = true;
            continue;
        }
        expectRefused($token['access_token'], $case);
        $refused[] = $token['issuer'];
    }
    if ($refused === []) {
        return 'n/a: no profile with another issuer left a token in this run';
    }

    return sprintf(
        'identity, set up for %s, refuses the access tokens of alice that %s issued, which their providers still answer%s',
        env('OIDC_ISSUER'),
        implode(' and ', $refused),
        $accepted ? ', and accepts the one of its own provider' : '',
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
    printf("== other providers, identity set up for %s\n", env('OIDC_ISSUER'));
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
    'identity' => static function () use ($provider, &$logins): string {
        $login = $logins[1] ?? $logins[0] ?? null;
        expect($login instanceof Login, 'no login succeeded');
        $accessToken = (string) $login->tokens['access_token'];
        $expected = ['principalId' => $login->principalId, 'displayName' => $provider->displayName(), 'email' => $provider->email()];
        foreach ([['GET', '/v1/me'], ['POST', '/v1/me/session'], ['GET', '/v1/me']] as [$method, $path]) {
            $answer = identity($method, $path, $accessToken);
            expect($answer['status'] === 200 && $answer['body'] === $expected, sprintf('%s %s answered %d: %s', $method, $path, $answer['status'], json_encode($answer['body'])));
        }

        return sprintf('with the %s access token web stored, GET /v1/me and the login hook answer the record web created at login: %s', jwtClaims($accessToken) === null ? 'opaque' : 'JWT', json_encode($expected));
    },
    'no token' => static function (): string {
        foreach (['without a token' => null, 'with a string that is no token' => 'not-a-token'] as $case => $token) {
            $answer = identity('GET', '/v1/me', $token);
            expect($answer['status'] === 401 && $answer['type'] === 'application/problem+json' && ($answer['body']['type'] ?? null) === 'unauthenticated', sprintf('GET /v1/me %s answered %d %s: %s', $case, $answer['status'], $answer['type'], json_encode($answer['body'])));
        }

        return 'without a token, or with a string that is no token, identity answers a 401 problem';
    },
    'expired token' => static function () use ($provider, &$logins): string {
        $login = $logins[0] ?? null;
        expect($login instanceof Login, 'no login succeeded');
        $token = $provider->expiringToken();
        $before = identity('GET', '/v1/me', $token->accessToken);
        expect(time() < $token->expiresAt, 'the token expired before identity was asked');
        expect($before['status'] === 200 && ($before['body']['principalId'] ?? null) === $login->principalId, sprintf('before it expired GET /v1/me answered %d: %s', $before['status'], json_encode($before['body'])));
        sleep(max(0, $token->expiresAt - time()) + 2);
        expectRefused($token->accessToken, 'an expired access token');

        return 'identity accepts an access token of alice until it expires, then answers a 401 problem';
    },
    'another issuer' => static function () use ($provider, $handler): string {
        if ($handler === 'oidc_user_info') {
            return 'n/a: oidc_user_info checks no issuer (ADR-020)';
        }
        $token = $provider->tokenOfAnotherIssuer();
        expect($token !== null, 'the provider of the profile gives no token of another issuer');
        $issuer = jwtClaims($token)['iss'] ?? null;
        expect(is_string($issuer) && $issuer !== env('OIDC_ISSUER'), sprintf('the token carries the issuer %s', json_encode($issuer)));
        expectAnsweredByIssuer(text(discovery(), 'userinfo_endpoint'), $token, 'the token of another issuer');
        expectRefused($token, 'a token of the issuer ' . $issuer);

        return sprintf('identity refuses an access token of alice that the provider signed with the issuer %s', $issuer);
    },
    'another client' => static function () use ($provider, $handler): string {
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
        expectRefused($token, 'a token of another client');

        return sprintf('identity refuses an access token of alice for %s, outside OIDC_AUDIENCES', json_encode($audiences));
    },
    'other providers' => static function () use ($profile, &$logins): string {
        $checked = checkOtherProviders();
        $login = $logins[1] ?? $logins[0] ?? null;
        expect($login instanceof Login, 'no login succeeded');
        $handover = ['issuer' => env('OIDC_ISSUER'), 'userinfo' => text(discovery(), 'userinfo_endpoint'), 'access_token' => $login->tokens['access_token']];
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
