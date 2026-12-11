<?php

declare(strict_types=1);

// Signs in to web as alice through Traefik and authentik and checks the session and the token store in Valkey, the
// login hook that web calls and the name of identity on the landing page, also after renaming her at authentik, the
// endpoints of identity with her access token, and a new login once identity refuses the token of a session, from a
// container of the dev base image: php check-login.php, with AUTHENTIK_URL, AUTHENTIK_TOKEN, APP_URL, API_URL,
// DEV_USER_PASSWORD, CELL_NAMESPACE, WEB_TOKEN_KEY and VALKEY_HOST set. `make test-login` runs it against the running
// stack.

require '/docker/authentik/api.php';

const USER = 'alice';
const NAME = 'Alice Example';
const RENAMED = 'Alice Renamed';
const EMAIL = 'alice@example.com';
const SESSION_COOKIE = '__Host-gm_session';
const SESSION_PREFIX = 'web:session:';
const TOKEN_PREFIX = 'web:tokens:';
const TOKEN_ATTRIBUTES = ['oauth2_access_token', 'oidc_id_token', 'oauth2_refresh_token'];

/**
 * A browser at web: its own cookies, no redirects followed, every Set-Cookie header kept.
 */
final class Browser
{
    private readonly CurlHandle $curl;

    public function __construct()
    {
        $curl = curl_init();
        if ($curl === false) {
            throw new RuntimeException('curl_init() failed');
        }
        $this->curl = $curl;
        curl_setopt_array($this->curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => '']);
    }

    /**
     * @return array{status: int, location: string|null, cookies: list<string>, body: string}
     */
    public function get(string $url): array
    {
        $location = null;
        $cookies = [];
        curl_setopt_array($this->curl, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $curl, string $header) use (&$location, &$cookies): int {
                if (preg_match('/^location:\s*(\S+)/i', $header, $match) === 1) {
                    $location = $match[1];
                }
                if (preg_match('/^set-cookie:\s*(.+?)\s*$/i', $header, $match) === 1) {
                    $cookies[] = $match[1];
                }

                return strlen($header);
            },
        ]);
        $body = curl_exec($this->curl);
        if (!is_string($body)) {
            throw new RuntimeException(sprintf('GET %s failed: %s', $url, curl_error($this->curl)));
        }

        return ['status' => curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), 'location' => $location, 'cookies' => $cookies, 'body' => $body];
    }

    /**
     * The cookies the browser holds, by name.
     *
     * @return array<string, string>
     */
    public function cookies(): array
    {
        $cookies = [];
        foreach ((array) curl_getinfo($this->curl, CURLINFO_COOKIELIST) as $line) {
            $fields = explode("\t", (string) $line);
            if (count($fields) === 7) {
                $cookies[$fields[5]] = $fields[6];
            }
        }

        return $cookies;
    }
}

/**
 * What one login left behind.
 */
final readonly class Login
{
    /**
     * @param array<string, mixed> $tokens the decrypted value of the token store
     */
    public function __construct(
        public Browser $browser,
        public string $sessionId,
        public string $principalId,
        public array $tokens,
    ) {}
}

/**
 * UUIDv5 of RFC 9562, independent of the code under check.
 */
function uuid5(string $namespace, string $name): string
{
    $bytes = hex2bin(str_replace('-', '', $namespace));
    expect(is_string($bytes) && strlen($bytes) === 16, sprintf('%s is not a UUID', $namespace));
    $hash = substr(sha1($bytes . $name), 0, 32);
    $hash[12] = '5';
    $hash[16] = dechex((hexdec($hash[16]) & 0x3) | 0x8);

    return implode('-', [substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20)]);
}

/**
 * @return array<mixed>
 */
function claims(string $jws): array
{
    $parts = explode('.', $jws);
    expect(count($parts) === 3, 'the ID token is not a JWS in compact serialization');
    $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
    expect(is_array($claims), 'the claims of the ID token are not a JSON object');

    return $claims;
}

/**
 * @return array<string, string>
 */
function query(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return array_filter($query, is_string(...));
}

/**
 * The tokens web stored for a session, decrypted as web encrypts them.
 *
 * @return array<string, mixed>
 */
function storedTokens(Redis $valkey, string $sessionId): array
{
    $name = TOKEN_PREFIX . $sessionId;
    $value = $valkey->get($name);
    expect(is_string($value) && strlen($value) > SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES, sprintf('Valkey holds no tokens under %s', $name));
    $key = base64_decode(env('WEB_TOKEN_KEY'), true);
    expect(is_string($key), 'WEB_TOKEN_KEY is not base64');
    $nonce = substr($value, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($value, strlen($nonce)), $name, $nonce, $key);
    expect(is_string($plaintext), sprintf('the value under %s does not decrypt with WEB_TOKEN_KEY and its name', $name));
    $tokens = json_decode($plaintext, true);
    expect(is_array($tokens), 'the decrypted tokens are not a JSON object');
    foreach (['access_token', 'id_token', 'refresh_token'] as $kind) {
        expect(is_string($tokens[$kind] ?? null) && $tokens[$kind] !== '', sprintf('the token store holds no %s', $kind));
        expect(!str_contains($value, $tokens[$kind]), sprintf('the %s is stored in plain text', $kind));
    }

    return array_filter($tokens, is_string(...), ARRAY_FILTER_USE_KEY);
}

/**
 * Replaces the access token of a session in the token store, encrypted as web encrypts it.
 */
function replaceAccessToken(Redis $valkey, string $sessionId, string $accessToken): void
{
    $tokens = storedTokens($valkey, $sessionId);
    $tokens['access_token'] = $accessToken;
    $name = TOKEN_PREFIX . $sessionId;
    $key = base64_decode(env('WEB_TOKEN_KEY'), true);
    expect(is_string($key), 'WEB_TOKEN_KEY is not base64');
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(json_encode($tokens, JSON_THROW_ON_ERROR), $name, $nonce, $key);
    expect($valkey->set($name, $nonce . $ciphertext, ['KEEPTTL']) === true, sprintf('Valkey did not store the tokens under %s', $name));
}

/**
 * A request to identity through Traefik, with a bearer access token when one is given, and no request body.
 *
 * @return array{status: int, type: string, body: array<mixed>}
 */
function identity(string $method, string $path, ?string $accessToken = null): array
{
    $curl = curl_init(env('API_URL') . '/identity' . $path);
    expect($curl !== false, 'curl_init() failed');
    $headers = ['Accept: application/json', 'Content-Type:'];
    if ($accessToken !== null) {
        $headers[] = 'Authorization: Bearer ' . $accessToken;
    }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
    if ($method === 'POST') {
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '']);
    }
    $answer = curl_exec($curl);
    expect(is_string($answer), sprintf('%s %s failed: %s', $method, $path, curl_error($curl)));
    $body = json_decode($answer, true);
    expect(is_array($body), sprintf('%s %s did not answer with JSON: %s', $method, $path, substr($answer, 0, 200)));

    return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'type' => (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE), 'body' => $body];
}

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
 * Runs one login from the first request to the landing page, which shows $name, and checks what each step leaves in
 * the browser.
 */
function login(Redis $valkey, string $name = NAME): Login
{
    $app = env('APP_URL');
    $authentik = env('AUTHENTIK_URL');
    $browser = new Browser();

    $start = $browser->get($app . '/');
    $authorize = $start['location'] ?? '';
    expect($start['status'] === 302 && str_starts_with($authorize, $authentik . '/application/o/authorize/?'), sprintf('the landing page answered %d to %s, not to the authorization endpoint of authentik', $start['status'], $authorize));
    $query = query($authorize);
    expect(($query['code_challenge_method'] ?? null) === 'S256', 'the authorization request has no code_challenge_method S256');
    expect(preg_match('/^[A-Za-z0-9_-]{43}$/', $query['code_challenge'] ?? '') === 1, 'the authorization request has no S256 code_challenge');
    expect(($query['redirect_uri'] ?? null) === $app . '/oidc/callback', sprintf('the redirect URI is %s', $query['redirect_uri'] ?? 'missing'));

    $provider = new Client($authentik);
    signIn($provider, USER, env('DEV_USER_PASSWORD'));
    $consent = $provider->request('GET', $authorize, follow: false);
    $callback = $consent['location'] ?? '';
    expect(str_starts_with($callback, $app . '/oidc/callback?'), sprintf('authentik answered the authorization request with %d to %s', $consent['status'], $callback));

    $returned = $browser->get($callback);
    expect($returned['status'] === 302 && in_array($returned['location'], [$app . '/', '/'], true), sprintf('the callback answered %d to %s, not to the landing page', $returned['status'], $returned['location'] ?? 'nowhere'));
    $sessionCookies = array_values(array_filter($returned['cookies'], static fn(string $cookie): bool => str_starts_with($cookie, SESSION_COOKIE . '=')));
    expect(count($sessionCookies) === 1, 'the callback set no new session cookie');
    $attributes = array_map(strtolower(...), array_map(trim(...), array_slice(explode(';', $sessionCookies[0]), 1)));
    foreach (['secure', 'httponly', 'samesite=lax', 'path=/'] as $attribute) {
        expect(in_array($attribute, $attributes, true), sprintf('the session cookie lacks %s: %s', $attribute, $sessionCookies[0]));
    }

    $landing = $browser->get($app . '/');
    expect($landing['status'] === 200 && str_contains($landing['body'], 'Signed in as ' . $name), sprintf('the landing page answered %d without the name %s of %s', $landing['status'], $name, USER));

    $cookies = $browser->cookies();
    expect(array_keys($cookies) === [SESSION_COOKIE], sprintf('the browser holds the cookies %s, expected only %s', implode(', ', array_keys($cookies)), SESSION_COOKIE));
    $sessionId = $cookies[SESSION_COOKIE];
    $payload = $valkey->get(SESSION_PREFIX . $sessionId);
    expect(is_string($payload) && $payload !== '', sprintf('Valkey holds no session under %s', SESSION_PREFIX . $sessionId));
    $tokens = storedTokens($valkey, $sessionId);
    $seen = implode("\n", [$payload, $landing['body'], $start['body'], $returned['body'], ...$returned['cookies'], ...$start['cookies'], ...array_values($cookies)]);
    foreach (['access_token', 'id_token', 'refresh_token'] as $kind) {
        $token = $tokens[$kind];
        expect(is_string($token) && !str_contains($seen, $token), sprintf('the %s is in a cookie, in the HTML or in the session payload', $kind));
    }
    foreach (TOKEN_ATTRIBUTES as $attribute) {
        expect(!str_contains($payload, $attribute), sprintf('the session payload names %s', $attribute));
    }
    expect($valkey->ttl(TOKEN_PREFIX . $sessionId) > 0, 'the tokens do not expire');

    $subject = claims((string) $tokens['id_token'])['sub'] ?? null;
    expect(is_string($subject) && $subject !== '', 'the ID token has no sub');
    $principalId = uuid5(env('CELL_NAMESPACE'), $subject);
    expect(str_contains($payload, $principalId), sprintf('the session payload does not carry the principal id %s', $principalId));

    return new Login($browser, $sessionId, $principalId, $tokens);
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

        return sprintf('%s goes from the landing page to authentik with an S256 code challenge and back to the landing page with the name; the browser holds only %s (Secure, HttpOnly, SameSite=Lax); no token is in a cookie, in the HTML or in the session payload, all are encrypted under %s<session id>', USER, SESSION_COOKIE, TOKEN_PREFIX);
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
        $hook = identity('POST', '/v1/me/session', $accessToken);
        expect($hook['status'] === 200 && $hook['body'] === $expected, sprintf('POST /v1/me/session answered %d: %s', $hook['status'], json_encode($hook['body'])));
        $me = identity('GET', '/v1/me', $accessToken);
        expect($me['status'] === 200 && $me['body'] === $expected, sprintf('GET /v1/me answered %d: %s', $me['status'], json_encode($me['body'])));
        foreach (['without a token' => null, 'with a token that is not one' => 'not-a-token'] as $case => $token) {
            $refused = identity('GET', '/v1/me', $token);
            expect($refused['status'] === 401 && $refused['type'] === 'application/problem+json' && ($refused['body']['type'] ?? null) === 'unauthenticated', sprintf('GET /v1/me %s answered %d %s: %s', $case, $refused['status'], $refused['type'], json_encode($refused['body'])));
        }

        return sprintf('after the login of web identity holds the record of %s under the principal id %s, which GET /v1/me with her access token answers, and the login hook, POST /v1/me/session, the same; without a token or with another string identity answers a 401 problem', USER, $login->principalId);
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
    'refused token' => static function () use ($valkey, &$logins): string {
        $logins[] = $login = login($valkey);
        replaceAccessToken($valkey, $login->sessionId, 'not-a-token');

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
