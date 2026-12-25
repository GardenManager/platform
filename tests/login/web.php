<?php

declare(strict_types=1);

// A browser at web and what a login leaves in Valkey, for check-login.php and the conformance check; it needs env() and
// expect() of docker/authentik/api.php.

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
        return $this->send($url, [CURLOPT_HTTPGET => true, CURLOPT_HTTPHEADER => []]);
    }

    /**
     * Submits a form of the page at $origin.
     *
     * @param array<string, string> $fields
     *
     * @return array{status: int, location: string|null, cookies: list<string>, body: string}
     */
    public function post(string $url, array $fields, string $origin): array
    {
        return $this->send($url, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_HTTPHEADER => ['Origin: ' . $origin]]);
    }

    /**
     * @param array<int, mixed> $options
     *
     * @return array{status: int, location: string|null, cookies: list<string>, body: string}
     */
    private function send(string $url, array $options): array
    {
        $location = null;
        $cookies = [];
        curl_setopt_array($this->curl, $options + [
            CURLOPT_URL => $url,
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
            throw new RuntimeException(sprintf('the request of %s failed: %s', (string) strtok($url, '?'), curl_error($this->curl)));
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
 * Changes the tokens of a session in the token store, encrypted as web encrypts them.
 *
 * @param array<string, string|int> $changes
 */
function changeTokens(Redis $valkey, string $sessionId, array $changes): void
{
    $tokens = [...storedTokens($valkey, $sessionId), ...$changes];
    $name = TOKEN_PREFIX . $sessionId;
    $key = base64_decode(env('WEB_TOKEN_KEY'), true);
    expect(is_string($key), 'WEB_TOKEN_KEY is not base64');
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(json_encode($tokens, JSON_THROW_ON_ERROR), $name, $nonce, $key);
    expect($valkey->set($name, $nonce . $ciphertext, ['KEEPTTL']) === true, sprintf('Valkey did not store the tokens under %s', $name));
}

/**
 * Requests the landing page $requests times at once with the session of the login.
 *
 * @return list<array{status: int, location: string}>
 */
function landingPages(Login $login, int $requests): array
{
    $multi = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < $requests; ++$i) {
        $curl = curl_init(env('APP_URL') . '/');
        expect($curl !== false, 'curl_init() failed');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIE => SESSION_COOKIE . '=' . $login->sessionId]);
        curl_multi_add_handle($multi, $curl);
        $handles[] = $curl;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi);
    } while ($running > 0);

    return array_map(static fn(CurlHandle $curl): array => ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'location' => (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL)], $handles);
}

/**
 * Lets the access token of the login expire and requests the landing page eight times at once, twice in a row. The
 * second round fails when the provider saw a refresh token again in the first and revoked its successors.
 */
function checkRefresh(Redis $valkey, Login $login): string
{
    $before = storedTokens($valkey, $login->sessionId);
    foreach (['first', 'second'] as $round) {
        $tokens = storedTokens($valkey, $login->sessionId);
        changeTokens($valkey, $login->sessionId, ['access_token_expires_at' => time() - 1]);

        foreach (landingPages($login, 8) as $page) {
            // The landing page leads a user without a tenant to the onboarding.
            expect($page['status'] === 200 || $page['location'] === env('APP_URL') . '/welcome', sprintf('in the %s round a request with an expired access token answered %d to %s', $round, $page['status'], $page['location']));
        }
        $refreshed = storedTokens($valkey, $login->sessionId);
        foreach (['access_token', 'refresh_token'] as $kind) {
            expect($refreshed[$kind] !== $tokens[$kind], sprintf('the %s round left the %s as it was', $round, $kind));
        }
        expect(is_int($refreshed['access_token_expires_at'] ?? null) && $refreshed['access_token_expires_at'] > time() + 60, sprintf('the %s round stored no later expiry', $round));
        expect(($refreshed['logged_in_at'] ?? null) === $before['logged_in_at'], 'a refresh changed the time of the login');
    }
    $me = identity('GET', '/v1/me', (string) $refreshed['access_token']);
    expect($me['status'] === 200 && ($me['body']['principalId'] ?? null) === $login->principalId, sprintf('GET /v1/me with the refreshed access token answered %d: %s', $me['status'], json_encode($me['body'])));

    return 'eight requests at once with an expired access token all succeed in the same session, twice in a row, with a rotated refresh token, and identity takes the new access token';
}

/**
 * Lets the access token of the login expire with a refresh token that the provider refuses, which ends the session.
 */
function checkRefusedRefresh(Redis $valkey, Login $login, string $authorizationEndpoint): string
{
    changeTokens($valkey, $login->sessionId, ['access_token_expires_at' => time() - 1, 'refresh_token' => 'not-a-refresh-token']);

    $refused = $login->browser->get(env('APP_URL') . '/');
    expect($refused['status'] === 302 && in_array($refused['location'], [env('APP_URL') . '/', '/'], true), sprintf('with a refused refresh token the landing page answered %d to %s', $refused['status'], $refused['location'] ?? 'nowhere'));
    expect($valkey->exists(SESSION_PREFIX . $login->sessionId, TOKEN_PREFIX . $login->sessionId) === 0, 'the session or its tokens outlived the refused refresh token');
    $next = $login->browser->get(env('APP_URL') . '/');
    expect($next['status'] === 302 && str_starts_with($next['location'] ?? '', $authorizationEndpoint . '?'), sprintf('after the refused refresh token the landing page answered %d to %s', $next['status'], $next['location'] ?? 'nowhere'));

    return 'when the provider refuses the refresh token, web ends the session with its tokens and the next request starts a new login';
}

/**
 * A request to identity through Traefik, with a bearer access token when one is given, and no request body.
 *
 * @return array{status: int, type: string, body: array<mixed>}
 */
function identity(string $method, string $path, ?string $accessToken = null): array
{
    return api('identity', $method, $path, $accessToken);
}

/**
 * A request to the API of a service through Traefik, with a bearer access token when one is given, and no request body.
 *
 * @return array{status: int, type: string, body: array<mixed>}
 */
function api(string $service, string $method, string $path, ?string $accessToken = null): array
{
    $curl = curl_init(sprintf('%s/%s%s', env('API_URL'), $service, $path));
    expect($curl !== false, 'curl_init() failed');
    $headers = ['Accept: application/json', 'Content-Type:'];
    if ($accessToken !== null) {
        $headers[] = 'Authorization: Bearer ' . $accessToken;
    }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
    if ($method !== 'GET') {
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => '']);
    }
    $answer = curl_exec($curl);
    expect(is_string($answer), sprintf('%s %s of %s failed: %s', $method, $path, $service, curl_error($curl)));
    $body = json_decode($answer, true);
    expect(is_array($body), sprintf('%s %s of %s did not answer with JSON: %s', $method, $path, $service, substr($answer, 0, 200)));

    return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'type' => (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE), 'body' => $body];
}


/**
 * The page web shows at $location, through the redirects inside web: the landing page leads a user without a tenant to
 * the onboarding, and the page that waits for a tenant into it.
 *
 * @return array{status: int, location: string|null, cookies: list<string>, body: string}
 */
function landedPage(Browser $browser, string $app, string $location): array
{
    for ($hops = 0; ; ++$hops) {
        $page = $browser->get(str_starts_with($location, '/') ? $app . $location : $location);
        if (!in_array($page['status'], [302, 303], true) || $hops === 2 || !str_starts_with((string) $page['location'], '/')) {
            return $page;
        }
        $location = (string) $page['location'];
    }
}

/**
 * Runs one login from the first request to the page it lands on, the landing page, the tenant it enters, the page
 * that waits for a new tenant or the onboarding, which shows $name inside the app shell, and checks what each step leaves in the browser. $signIn takes
 * the authorization request web redirects to, signs the test user in at the provider and returns the callback to web
 * the provider answers with; the session has to carry UUIDv5 of $subject in CELL_NAMESPACE.
 *
 * @param Closure(string): string $signIn
 */
function loginToWeb(Redis $valkey, string $authorizationEndpoint, Closure $signIn, string $subject, string $name): Login
{
    $app = env('APP_URL');
    $browser = new Browser();

    $start = $browser->get($app . '/');
    $authorize = $start['location'] ?? '';
    expect($start['status'] === 302 && str_starts_with($authorize, $authorizationEndpoint . '?'), sprintf('the landing page answered %d to %s, not to the authorization endpoint %s', $start['status'], $authorize, $authorizationEndpoint));
    $query = query($authorize);
    expect(($query['code_challenge_method'] ?? null) === 'S256', 'the authorization request has no code_challenge_method S256');
    expect(preg_match('/^[A-Za-z0-9_-]{43}$/', $query['code_challenge'] ?? '') === 1, 'the authorization request has no S256 code_challenge');
    expect(($query['redirect_uri'] ?? null) === $app . '/oidc/callback', sprintf('the redirect URI is %s', $query['redirect_uri'] ?? 'missing'));

    $callback = $signIn($authorize);
    expect(str_starts_with($callback, $app . '/oidc/callback?'), sprintf('the provider answered the authorization request with %s', $callback));

    $returned = $browser->get($callback);
    expect($returned['status'] === 302 && preg_match('#^(' . preg_quote($app, '#') . ')?/(t/[0-9A-HJKMNP-TV-Z]{26}|tenants/[0-9A-HJKMNP-TV-Z]{26}/pending)?$#', $returned['location'] ?? '') === 1, sprintf('the callback answered %d to %s, not to the landing page, a tenant or the page that waits for one', $returned['status'], $returned['location'] ?? 'nowhere'));
    $sessionCookies = array_values(array_filter($returned['cookies'], static fn(string $cookie): bool => str_starts_with($cookie, SESSION_COOKIE . '=')));
    expect(count($sessionCookies) === 1, 'the callback set no new session cookie');
    $attributes = array_map(strtolower(...), array_map(trim(...), array_slice(explode(';', $sessionCookies[0]), 1)));
    foreach (['secure', 'httponly', 'samesite=lax', 'path=/'] as $attribute) {
        expect(in_array($attribute, $attributes, true), sprintf('the session cookie lacks %s: %s', $attribute, $sessionCookies[0]));
    }

    $landing = landedPage($browser, $app, (string) $returned['location']);
    expect($landing['status'] === 200, sprintf('the page the login landed on answered %d', $landing['status']));
    foreach (['skip-link', 'shell-sidebar', 'navigation', 'shell-header', 'breadcrumbs', 'user-menu', 'shell-main', 'toaster'] as $part) {
        expect(str_contains($landing['body'], sprintf('data-test="%s"', $part)), sprintf('the landing page has no %s of the app shell', $part));
    }
    expect(str_contains($landing['body'], sprintf('data-test="user-name">%s<', htmlspecialchars($name))), sprintf('the user menu of the app shell does not show the name %s', $name));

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

    $principalId = uuid5(env('CELL_NAMESPACE'), $subject);
    expect(str_contains($payload, $principalId), sprintf('the session payload does not carry the principal id %s, UUIDv5 of the subject %s', $principalId, $subject));

    return new Login($browser, $sessionId, $principalId, $tokens);
}
