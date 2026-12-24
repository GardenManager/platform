<?php

declare(strict_types=1);

// Signs in to web as alice through Traefik and authentik and checks the session and the token store in Valkey, the
// app shell of the landing page, the login hook that web calls and the name of identity on the landing page, also
// after renaming her at authentik, the endpoints of identity with her access token, the refresh of an expired access
// token by parallel requests, her new name in identity after a refresh, and a new login once identity or authentik
// refuses the tokens of a session, from a container of the dev base image: php check-login.php, with AUTHENTIK_URL,
// AUTHENTIK_TOKEN, APP_URL, API_URL, DEV_USER_PASSWORD, CELL_NAMESPACE, WEB_TOKEN_KEY and VALKEY_HOST set.
// `make test-login` runs it against the running stack.

require '/docker/authentik/api.php';
require '/tests/login/web.php';

const USER = 'alice';
const NAME = 'Alice Example';
const RENAMED = 'Alice Renamed';
const EMAIL = 'alice@example.com';

/**
 * Sets the name of the test user at authentik through its API.
 */
function renameUser(string $name): void
{
    $base = env('AUTHENTIK_URL');
    $user = one(new Client($base, env('AUTHENTIK_TOKEN')), '/api/v3/core/users/?username=' . USER);
    $curl = curl_init(sprintf('%s/api/v3/core/users/%s/', $base, (string) field($user, 'pk')));
    expect($curl !== false, 'curl_init() failed');
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => 'PATCH',
        CURLOPT_POSTFIELDS => json_encode(['name' => $name], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . env('AUTHENTIK_TOKEN')],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $answer = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    expect(is_string($answer) && $status === 200, sprintf('renaming %s at authentik answered %d: %s', USER, $status, is_string($answer) ? substr($answer, 0, 200) : curl_error($curl)));
}

/**
 * Runs one login of alice at authentik from the first request to the page it lands on, which shows $name.
 */
function login(Redis $valkey, string $name = NAME): Login
{
    static $subject = null;
    $authentik = env('AUTHENTIK_URL');
    $subject ??= text(one(new Client($authentik, env('AUTHENTIK_TOKEN')), '/api/v3/core/users/?username=' . USER), 'uuid');

    return loginToWeb($valkey, $authentik . '/application/o/authorize/', static function (string $authorize) use ($authentik): string {
        $provider = new Client($authentik);
        signIn($provider, USER, env('DEV_USER_PASSWORD'));

        return $provider->request('GET', $authorize, follow: false)['location'] ?? 'no redirect';
    }, $subject, $name);
}

$valkey = new Redis();
$valkey->connect(env('VALKEY_HOST'));
$logins = [];

$checks = [
    'uuid5' => static function (): string {
        expect(uuid5('9c1f4f5e-6a0b-4f0e-8d2a-3b7c5e1d9a42', 'alice@example.com') === 'bd3df632-24b0-5f38-9c25-b210cf27ec26', 'uuid5() of this check is wrong');

        return 'the UUIDv5 of this check matches Python\'s uuid.uuid5()';
    },
    'login' => static function () use ($valkey, &$logins): string {
        $logins[] = login($valkey);

        return sprintf('%s goes from the landing page to authentik with an S256 code challenge and back to the page the login lands on, inside the app shell with the name in its user menu; the browser holds only %s (Secure, HttpOnly, SameSite=Lax); no token is in a cookie, in the HTML or in the session payload, all are encrypted under %s<session id>', USER, SESSION_COOKIE, TOKEN_PREFIX);
    },
    'lifetime' => static function () use ($valkey, &$logins): string {
        $login = $logins[0] ?? null;
        expect($login instanceof Login, 'the first login failed');
        $valkey->expire(TOKEN_PREFIX . $login->sessionId, 60);

        $next = $login->browser->get(env('APP_URL') . '/');
        expect($next['status'] === 200, sprintf('the landing page answered %d', $next['status']));
        $session = $valkey->ttl(SESSION_PREFIX . $login->sessionId);
        $tokens = $valkey->ttl(TOKEN_PREFIX . $login->sessionId);
        expect(is_int($session) && is_int($tokens) && $tokens > 60 && abs($session - $tokens) <= 5, sprintf('after a request the session expires in %s s and its tokens in %s s', var_export($session, true), var_export($tokens, true)));

        return sprintf('a request restarts the lifetime of the tokens with that of the session, %d s', $tokens);
    },
    'second login' => static function () use ($valkey, &$logins): string {
        expect(count($logins) === 1, 'the first login failed');
        $logins[] = login($valkey);
        [$first, $second] = $logins;
        expect($first->sessionId !== $second->sessionId, 'both logins have the same session');
        expect($first->principalId === $second->principalId, sprintf('the principal id changed from %s to %s', $first->principalId, $second->principalId));

        return sprintf('a second login of %s gets another session and the same principal id %s, UUIDv5 of the subject in CELL_NAMESPACE', USER, $second->principalId);
    },
    'login hook' => static function () use (&$logins): string {
        $login = $logins[1] ?? null;
        expect($login instanceof Login, 'the second login failed');
        $accessToken = (string) $login->tokens['access_token'];
        $expected = ['principalId' => $login->principalId, 'displayName' => NAME, 'email' => EMAIL];

        $record = identity('GET', '/v1/me', $accessToken);
        expect($record['status'] === 200 && $record['body'] === $expected, sprintf('after the login of web GET /v1/me answered %d: %s', $record['status'], json_encode($record['body'])));
        $hook = identity('PUT', '/v1/me/session', $accessToken);
        expect($hook['status'] === 200 && $hook['body'] === $expected, sprintf('PUT /v1/me/session answered %d: %s', $hook['status'], json_encode($hook['body'])));
        $me = identity('GET', '/v1/me', $accessToken);
        expect($me['status'] === 200 && $me['body'] === $expected, sprintf('GET /v1/me answered %d: %s', $me['status'], json_encode($me['body'])));
        foreach (['without a token' => null, 'with a token that is not one' => 'not-a-token'] as $case => $token) {
            $refused = identity('GET', '/v1/me', $token);
            expect($refused['status'] === 401 && $refused['type'] === 'application/problem+json' && ($refused['body']['type'] ?? null) === 'unauthenticated', sprintf('GET /v1/me %s answered %d %s: %s', $case, $refused['status'], $refused['type'], json_encode($refused['body'])));
        }

        return sprintf('after the login of web identity holds the record of %s under the principal id %s, which GET /v1/me with her access token answers, and the renewal of the session, PUT /v1/me/session, the same; without a token or with another string identity answers a 401 problem', USER, $login->principalId);
    },
    'renamed at authentik' => static function () use ($valkey, &$logins): string {
        $earlier = $logins[1] ?? null;
        expect($earlier instanceof Login, 'the second login failed');
        try {
            renameUser(RENAMED);
            $logins[] = $renamed = login($valkey, RENAMED);

            $record = identity('GET', '/v1/me', (string) $renamed->tokens['access_token']);
            expect(($record['body']['displayName'] ?? null) === RENAMED, sprintf('after the login of web GET /v1/me answered %s', json_encode($record['body'])));
            $landing = $earlier->browser->get(env('APP_URL') . '/');
            expect($landing['status'] === 200 && str_contains($landing['body'], 'Signed in as ' . RENAMED), sprintf('the landing page of the session that signed in as %s answered %d without the name %s of identity', NAME, $landing['status'], RENAMED));
        } finally {
            renameUser(NAME);
            $logins[] = login($valkey);
        }

        return sprintf('renamed to %s at authentik, %s gets the new name in identity through the login hook of her next login to web, and the landing page of her earlier session, which signed in as %s, shows the name of identity', RENAMED, USER, NAME);
    },
    'refresh' => static function () use ($valkey, &$logins): string {
        $login = $logins[1] ?? null;
        expect($login instanceof Login, 'the second login failed');

        return checkRefresh($valkey, $login);
    },
    'renamed during a session' => static function () use ($valkey, &$logins): string {
        $login = $logins[1] ?? null;
        expect($login instanceof Login, 'the second login failed');
        try {
            renameUser(RENAMED);
            changeTokens($valkey, $login->sessionId, ['access_token_expires_at' => time() - 1]);
            $page = $login->browser->get(env('APP_URL') . '/');
            expect($page['status'] === 200, sprintf('the landing page answered %d', $page['status']));
            $accessToken = (string) storedTokens($valkey, $login->sessionId)['access_token'];
            // web renews the session at identity after it sent the page.
            $deadline = time() + 10;
            do {
                $name = identity('GET', '/v1/me', $accessToken)['body']['displayName'] ?? null;
            } while ($name !== RENAMED && time() < $deadline && usleep(200_000) === null);
            expect($name === RENAMED, sprintf('identity still holds the name %s 10 s after a refresh', json_encode($name)));
        } finally {
            renameUser(NAME);
            $logins[] = login($valkey);
        }

        return sprintf('renamed to %s at authentik, %s gets the new name in identity after the next refresh, without a new login', RENAMED, USER);
    },
    'refused refresh' => static function () use ($valkey, &$logins): string {
        $logins[] = $login = login($valkey);

        return checkRefusedRefresh($valkey, $login, env('AUTHENTIK_URL') . '/application/o/authorize/');
    },
    'refused token' => static function () use ($valkey, &$logins): string {
        $logins[] = $login = login($valkey);
        changeTokens($valkey, $login->sessionId, ['access_token' => 'not-a-token']);

        $refused = $login->browser->get(env('APP_URL') . '/');
        expect($refused['status'] === 302 && in_array($refused['location'], [env('APP_URL') . '/', '/'], true), sprintf('with a token identity refuses the landing page answered %d to %s', $refused['status'], $refused['location'] ?? 'nowhere'));
        expect($valkey->exists(SESSION_PREFIX . $login->sessionId, TOKEN_PREFIX . $login->sessionId) === 0, 'the session or its tokens outlived the refused token');
        $next = $login->browser->get(env('APP_URL') . '/');
        expect($next['status'] === 302 && str_starts_with($next['location'] ?? '', env('AUTHENTIK_URL') . '/application/o/authorize/?'), sprintf('after the refused token the landing page answered %d to %s', $next['status'], $next['location'] ?? 'nowhere'));

        return 'when identity refuses the access token of a session, web ends the session with its tokens and the next request starts a new login at authentik';
    },
    'session deleted' => static function () use ($valkey, &$logins): string {
        $login = $logins[1] ?? null;
        expect($login instanceof Login, 'the second login failed');
        $valkey->del(SESSION_PREFIX . $login->sessionId);

        $next = $login->browser->get(env('APP_URL') . '/');
        expect($next['status'] === 302 && str_starts_with($next['location'] ?? '', env('AUTHENTIK_URL') . '/application/o/authorize/?'), sprintf('without its session the landing page answered %d to %s', $next['status'], $next['location'] ?? 'nowhere'));

        return 'without its session key in Valkey the next request starts a new login at authentik';
    },
    'failed callback' => static function (): string {
        $app = env('APP_URL');
        $browser = new Browser();
        $callback = $browser->get($app . '/oidc/callback?' . http_build_query(['code' => 'outdated', 'state' => 'outdated']));
        expect($callback['status'] === 302 && in_array($callback['location'], [$app . '/login/failed', '/login/failed'], true), sprintf('a callback with an outdated state answered %d to %s', $callback['status'], $callback['location'] ?? 'nowhere'));

        $page = $browser->get($app . '/login/failed');
        expect($page['status'] === 200 && str_contains($page['body'], 'href="/oidc/start"'), sprintf('the page of a failed login answered %d without a link to /oidc/start', $page['status']));

        return 'a callback with an outdated state lands on /login/failed, which links to /oidc/start';
    },
];

$failures = 0;
foreach ($checks as $name => $check) {
    try {
        printf("ok    %s: %s\n", $name, $check());
    } catch (Throwable $exception) {
        printf("FAIL  %s: %s\n", $name, $exception->getMessage());
        ++$failures;
    }
}

foreach ($logins as $login) {
    $valkey->del(SESSION_PREFIX . $login->sessionId, TOKEN_PREFIX . $login->sessionId);
}

if ($failures > 0) {
    printf("== %d check(s) failed\n", $failures);
    exit(1);
}
echo "== all checks passed\n";
