<?php

declare(strict_types=1);

// Pins the token profile of the authentik of development, from a container of the dev base image:
//   php check-tokens.php [--write], with AUTHENTIK_URL, AUTHENTIK_TOKEN, WEB_OIDC_CLIENT_SECRET and DEV_USER_PASSWORD set.
// alice signs in and runs the authorization code flow with PKCE for web and for two temporary clients, which the script
// creates and deletes again. The tokens are checked, normalized and compared with tokens/*.json; --write writes them.

require __DIR__ . '/api.php';

const USER = 'alice';
const REDIRECT_URI = 'https://app.gm.localtest.me/oidc/callback';
const SCOPE = 'openid email profile offline_access';
const ACCESS_TOKEN_LIFETIME = 300;
const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
const SECOND = 'token-check-second';
const DEFAULT_MODES = 'token-check-default';
/** The temporary clients: one like web, one with the issuer mode and subject mode of authentik left at their defaults. */
const TEMPORARY = [
    SECOND => ['issuer_mode' => 'global', 'sub_mode' => 'user_uuid'],
    DEFAULT_MODES => [],
];
/** Values that differ in every token, by claim or header name. */
const VOLATILE = [
    'kid' => '{key id}',
    'iat' => '{timestamp}',
    'exp' => '{timestamp}',
    'auth_time' => '{timestamp}',
    'jti' => '{random}',
    'sid' => '{random}',
    'uid' => '{random}',
    'nonce' => '{nonce}',
];

/**
 * A decoded JWS in compact serialization.
 */
final readonly class Jws
{
    /**
     * @param array<mixed> $header
     * @param array<mixed> $claims
     */
    private function __construct(
        public array $header,
        public array $claims,
        public string $input,
        public string $signature,
    ) {}

    public static function decode(string $token): self
    {
        expect(preg_match('/^([^.]+)\.([^.]+)\.([^.]*)$/', $token, $parts) === 1, 'the token is not a JWS in compact serialization');

        return new self(json(unbase64url($parts[1])), json(unbase64url($parts[2])), $parts[1] . '.' . $parts[2], unbase64url($parts[3]));
    }
}

/**
 * What one client got for alice.
 */
final readonly class Flow
{
    public Jws $access;
    public Jws $id;

    /**
     * @param array<mixed>                                                            $tokens        the token response
     * @param array{url: string, status: int, location: string|null, body: string} $userinfo      with the access token
     * @param array{url: string, status: int, location: string|null, body: string} $userinfoWithId with the ID token
     * @param array{url: string, status: int, location: string|null, body: string} $introspection by the same client
     */
    public function __construct(
        public array $tokens,
        public string $nonce,
        public array $userinfo,
        public array $userinfoWithId,
        public array $introspection,
    ) {
        $this->access = Jws::decode(text($tokens, 'access_token'));
        $this->id = Jws::decode(text($tokens, 'id_token'));
    }
}

/**
 * @return array<mixed>
 */
function json(string $text): array
{
    $value = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    expect(is_array($value), sprintf('not a JSON object: %s', substr($text, 0, 100)));

    return $value;
}

function encode(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function unbase64url(string $text): string
{
    $bytes = base64_decode(strtr($text, '-_', '+/'), true);
    expect(is_string($bytes), 'not base64url');

    return $bytes;
}

/**
 * Verifies an RS256 JWS with the key of the JWKS its kid names, read from the certificate in x5c and checked against
 * the modulus and exponent of the key.
 *
 * @param array<mixed> $jwks
 */
function verify(Jws $jws, array $jwks): void
{
    $kid = text($jws->header, 'kid');
    $keys = array_values(array_filter(nested($jwks, 'keys'), static fn(mixed $key): bool => is_array($key) && ($key['kid'] ?? null) === $kid));
    $jwk = $keys[0] ?? null;
    expect(count($keys) === 1 && is_array($jwk), sprintf('the JWKS has no single key with the kid %s', $kid));
    $certificate = nested($jwk, 'x5c')[0] ?? null;
    expect(is_string($certificate), 'the key has no certificate in x5c');
    $key = openssl_pkey_get_public("-----BEGIN CERTIFICATE-----\n" . chunk_split($certificate, 64, "\n") . "-----END CERTIFICATE-----\n");
    expect($key !== false, 'the certificate in x5c is not readable');
    $rsa = openssl_pkey_get_details($key)['rsa'] ?? null;
    expect(is_array($rsa) && is_string($rsa['n'] ?? null) && is_string($rsa['e'] ?? null), 'the certificate in x5c holds no RSA key');
    expect(
        ltrim($rsa['n'], "\0") === ltrim(unbase64url(text($jwk, 'n')), "\0") && $rsa['e'] === unbase64url(text($jwk, 'e')),
        'the certificate in x5c holds another key than n and e',
    );
    expect(openssl_verify($jws->input, $jws->signature, $key, OPENSSL_ALGO_SHA256) === 1, 'the signature does not verify with the key of the JWKS');
}

/**
 * Runs the authorization code flow with PKCE for one client, then asks the userinfo and introspection endpoints.
 */
function authorize(Client $browser, string $base, string $clientId, string $secret): Flow
{
    $verifier = base64url(random_bytes(32));
    $state = base64url(random_bytes(16));
    $nonce = base64url(random_bytes(16));
    $query = http_build_query([
        'client_id' => $clientId,
        'response_type' => 'code',
        'redirect_uri' => REDIRECT_URI,
        'scope' => SCOPE,
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => base64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ]);
    $response = $browser->request('GET', '/application/o/authorize/?' . $query, follow: false);
    $location = $response['location'] ?? '';
    expect(str_starts_with($location, REDIRECT_URI . '?'), sprintf('the authorization request of %s answered %d to %s', $clientId, $response['status'], $location));
    parse_str((string) parse_url($location, PHP_URL_QUERY), $callback);
    expect(($callback['state'] ?? null) === $state, sprintf('the callback of %s carries another state', $clientId));
    $code = $callback['code'] ?? null;
    expect(is_string($code), sprintf('the callback of %s carries no code: %s', $clientId, $location));
    $basic = 'Authorization: Basic ' . base64_encode($clientId . ':' . $secret);
    try {
        $tokens = new Client($base)->form('/application/o/token/', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => REDIRECT_URI,
            'code_verifier' => $verifier,
        ], [$basic]);
    } catch (RuntimeException $exception) {
        throw new RuntimeException(sprintf('the token request of %s failed: %s', $clientId, $exception->getMessage()), previous: $exception);
    }

    return new Flow(
        $tokens,
        $nonce,
        $browser->request('GET', '/application/o/userinfo/', null, ['Authorization: Bearer ' . text($tokens, 'access_token')]),
        $browser->request('GET', '/application/o/userinfo/', null, ['Authorization: Bearer ' . text($tokens, 'id_token')]),
        introspect($base, text($tokens, 'access_token'), $basic),
    );
}

/**
 * @return array{url: string, status: int, location: string|null, body: string}
 */
function introspect(string $base, string $token, string $basic): array
{
    return new Client($base)->request('POST', '/application/o/introspect/', http_build_query(['token' => $token]), [$basic, 'Content-Type: application/x-www-form-urlencoded']);
}

/**
 * Creates a temporary provider and application like web, with other modes, and returns the client secret.
 *
 * @param array<string, string> $modes
 */
function createClient(Client $api, string $name, array $modes): string
{
    $web = one($api, '/api/v3/providers/oauth2/?name=web');
    $secret = base64url(random_bytes(32));
    $provider = $api->post('/api/v3/providers/oauth2/', [
        'name' => $name,
        'authorization_flow' => field($web, 'authorization_flow'),
        'invalidation_flow' => field($web, 'invalidation_flow'),
        'client_type' => 'confidential',
        'client_id' => $name,
        'client_secret' => $secret,
        'grant_types' => field($web, 'grant_types'),
        'redirect_uris' => [['matching_mode' => 'strict', 'url' => REDIRECT_URI, 'redirect_uri_type' => 'authorization']],
        'signing_key' => field($web, 'signing_key'),
        'access_token_validity' => field($web, 'access_token_validity'),
        'property_mappings' => field($web, 'property_mappings'),
        ...$modes,
    ]);
    $api->post('/api/v3/core/applications/', ['name' => $name, 'slug' => $name, 'provider' => field($provider, 'pk')]);

    return $secret;
}

function deleteClients(Client $api): void
{
    foreach (array_keys(TEMPORARY) as $name) {
        foreach (lookup($api, '/api/v3/core/applications/?slug=' . $name) as $application) {
            $api->delete(sprintf('/api/v3/core/applications/%s/', is_array($application) ? text($application, 'slug') : '?'));
        }
        foreach (lookup($api, '/api/v3/providers/oauth2/?name=' . $name) as $provider) {
            $api->delete(sprintf('/api/v3/providers/oauth2/%s/', encode(is_array($provider) ? field($provider, 'pk') : null)));
        }
    }
}

/**
 * Replaces what differs between runs: volatile values by name, the given values wherever they appear, and the order of
 * the scopes and the groups, which authentik does not keep.
 *
 * @param array<mixed>          $data
 * @param array<string, string> $values
 *
 * @return array<mixed>
 */
function normalize(array $data, array $values): array
{
    foreach ($data as $key => $value) {
        if ($key === 'scope' && is_string($value)) {
            $scopes = explode(' ', $value);
            sort($scopes);
            $data[$key] = implode(' ', $scopes);
        } elseif ($key === 'groups' && is_array($value)) {
            sort($value);
            $data[$key] = $value;
        } elseif (is_string($key) && isset(VOLATILE[$key])) {
            $data[$key] = VOLATILE[$key];
        } elseif (is_string($value) && isset($values[$value])) {
            $data[$key] = $values[$value];
        }
    }
    ksort($data);

    return $data;
}

/**
 * What a flow got, without signatures, secrets and the values that differ between runs.
 *
 * @param array<string, string> $values
 *
 * @return array<string, mixed>
 */
function describe(Flow $flow, array $values): array
{
    $response = [];
    foreach ($flow->tokens as $key => $value) {
        $response[$key] = match ($key) {
            'access_token', 'id_token' => '{JWS}',
            'refresh_token' => is_string($value) && substr_count($value, '.') !== 2 ? sprintf('{opaque, %d characters}', strlen($value)) : '{not opaque}',
            default => $value,
        };
    }

    return [
        'token response' => normalize($response, $values),
        'access token' => ['header' => normalize($flow->access->header, $values), 'payload' => normalize($flow->access->claims, $values)],
        'ID token' => ['header' => normalize($flow->id->header, $values), 'payload' => normalize($flow->id->claims, $values)],
        'userinfo' => normalize(json($flow->userinfo['body']), $values),
        'introspection by the same client' => normalize(json($flow->introspection['body']), $values),
    ];
}

/**
 * @param array<string, mixed> $sample
 */
function compare(string $file, array $sample, bool $write): string
{
    $path = __DIR__ . '/tokens/' . $file;
    $expected = json_encode($sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    if ($write) {
        expect(file_put_contents($path, $expected) !== false, sprintf('cannot write %s', $path));

        return sprintf('wrote tokens/%s', $file);
    }
    $actual = file_get_contents($path);
    expect(is_string($actual), sprintf('cannot read %s', $path));
    if ($actual !== $expected) {
        $found = array_diff(explode("\n", $expected), explode("\n", $actual));
        $missing = array_diff(explode("\n", $actual), explode("\n", $expected));
        throw new RuntimeException(sprintf("tokens/%s differs: the tokens have\n%s\n  where the fixture has\n%s", $file, implode("\n", $found), implode("\n", $missing)));
    }

    return sprintf('the tokens match tokens/%s', $file);
}

/**
 * Creates the temporary clients, runs the flows of the three clients and reads what the checks compare them with. The
 * temporary clients are deleted again whatever happens.
 *
 * @return array{
 *     web: Flow,
 *     second: Flow,
 *     default: Flow,
 *     'foreign introspection': array{url: string, status: int, location: string|null, body: string},
 *     'web discovery': array<mixed>,
 *     'default discovery': array<mixed>,
 *     jwks: array<mixed>,
 *     'root discovery': array{url: string, status: int, location: string|null, body: string},
 * }
 */
function observe(Client $api, string $base): array
{
    deleteClients($api);
    try {
        $secondSecret = createClient($api, SECOND, TEMPORARY[SECOND]);
        $defaultSecret = createClient($api, DEFAULT_MODES, TEMPORARY[DEFAULT_MODES]);
        $browser = new Client($base);
        $stage = signIn($browser, USER, env('DEV_USER_PASSWORD'));
        expect(field($stage, 'component') === 'xak-flow-redirect', sprintf('%s is not signed in', USER));
        $webSecret = env('WEB_OIDC_CLIENT_SECRET');
        $web = authorize($browser, $base, 'web', $webSecret);
        $second = authorize($browser, $base, SECOND, $secondSecret);
        $webDiscovery = new Client($base)->get('/application/o/web/.well-known/openid-configuration');

        return [
            'web' => $web,
            'second' => $second,
            'default' => authorize($browser, $base, DEFAULT_MODES, $defaultSecret),
            'foreign introspection' => introspect($base, text($second->tokens, 'access_token'), 'Authorization: Basic ' . base64_encode('web:' . $webSecret)),
            'web discovery' => $webDiscovery,
            'default discovery' => new Client($base)->get(sprintf('/application/o/%s/.well-known/openid-configuration', DEFAULT_MODES)),
            'jwks' => new Client($base)->get(text($webDiscovery, 'jwks_uri')),
            'root discovery' => new Client($base)->request('GET', '/.well-known/openid-configuration'),
        ];
    } finally {
        deleteClients($api);
    }
}

/**
 * @param array<mixed> $claims
 */
function lifetime(array $claims): int
{
    $expiry = field($claims, 'exp');
    $issued = field($claims, 'iat');
    expect(is_int($expiry) && is_int($issued), 'exp or iat is not an integer');

    return $expiry - $issued;
}

$base = rtrim(env('AUTHENTIK_URL'), '/');
$options = getopt('', ['write']);
$write = is_array($options) && array_key_exists('write', $options);
$api = new Client($base, env('AUTHENTIK_TOKEN'));
$user = one($api, '/api/v3/core/users/?username=' . USER);
$uuid = text($user, 'uuid');
$hashedId = text($user, 'uid');

echo "== the token profile of authentik\n";
try {
    [
        'web' => $web,
        'second' => $second,
        'default' => $default,
        'foreign introspection' => $foreignIntrospection,
        'web discovery' => $webDiscovery,
        'default discovery' => $defaultDiscovery,
        'jwks' => $jwks,
        'root discovery' => $rootDiscovery,
    ] = observe($api, $base);
} catch (Throwable $exception) {
    printf("FAIL  token flow: %s\n", $exception->getMessage());
    exit(1);
}

$checks = [
    'discovery' => static function () use ($base, $webDiscovery, $defaultDiscovery, $rootDiscovery): string {
        expect(text($webDiscovery, 'issuer') === $base . '/', sprintf('the issuer of web is %s', text($webDiscovery, 'issuer')));
        expect($rootDiscovery['status'] === 404, sprintf('%s/.well-known/openid-configuration answered %d', $base, $rootDiscovery['status']));
        $issuer = sprintf('%s/application/o/%s/', $base, DEFAULT_MODES);
        expect(text($defaultDiscovery, 'issuer') === $issuer, sprintf('the issuer in the default issuer mode is %s', text($defaultDiscovery, 'issuer')));
        expect(($webDiscovery['authorization_response_iss_parameter_supported'] ?? false) !== true, 'the authorization response announces an iss parameter');

        return sprintf('in issuer mode global the issuer is %s/ while discovery stays under /application/o/<slug>/, and nothing answers at the issuer; by default the issuer is the application path', $base);
    },
    'access token' => static function () use ($base, $web, $jwks, $uuid): string {
        $header = $web->access->header;
        expect(($header['alg'] ?? null) === 'RS256' && ($header['typ'] ?? null) === 'JWT', sprintf('the header is %s, expected alg RS256 and typ JWT', encode($header)));
        verify($web->access, $jwks);
        $claims = $web->access->claims;
        expect(text($claims, 'iss') === $base . '/', sprintf('iss is %s', text($claims, 'iss')));
        expect(text($claims, 'sub') === $uuid && preg_match(UUID, $uuid) === 1, sprintf('sub is %s, expected the UUID of %s, %s', text($claims, 'sub'), USER, $uuid));
        expect(field($claims, 'aud') === 'web' && field($claims, 'azp') === 'web', sprintf('aud is %s and azp %s, expected the string web for both', encode(field($claims, 'aud')), encode(field($claims, 'azp'))));
        // exp is set when the token is created and iat when it is encoded, a second boundary may lie between them
        $lifetime = lifetime($claims);
        expect(in_array($lifetime, [ACCESS_TOKEN_LIFETIME - 1, ACCESS_TOKEN_LIFETIME], true), sprintf('the access token lives %d s, not 5 minutes', $lifetime));
        expect(field($web->tokens, 'token_type') === 'Bearer' && field($web->tokens, 'expires_in') === ACCESS_TOKEN_LIFETIME, 'the token response does not say Bearer for 300 s');

        return sprintf('a JWS with typ JWT, verified with the JWKS of web: iss %s/, sub the UUID of %s, aud and azp the string web, 5 minutes', $base, USER);
    },
    'ID token' => static function () use ($web, $jwks): string {
        verify($web->id, $jwks);
        $claims = $web->id->claims;
        $accessClaims = $web->access->claims;
        expect($web->id->header === $web->access->header, 'the ID token has another header than the access token');
        expect(field($claims, 'nonce') === $web->nonce, 'the nonce differs from the one sent');
        expect(!array_key_exists('azp', $claims), 'the ID token has azp');
        $extra = array_keys(array_diff_key($accessClaims, $claims));
        sort($extra);
        expect($extra === ['azp', 'scope', 'uid'], sprintf('the access token adds [%s] to the ID token', implode(', ', $extra)));
        foreach ($claims as $name => $value) {
            expect(($accessClaims[$name] ?? null) === $value, sprintf('the claim %s differs between the ID token and the access token', $name));
        }
        expect($web->userinfoWithId['status'] === 401, sprintf('the userinfo endpoint answered %d to the ID token', $web->userinfoWithId['status']));

        return 'the same header and claims as the access token, without azp, scope and uid, so typ cannot tell them apart; the userinfo endpoint refuses it';
    },
    'userinfo and introspection' => static function () use ($web, $uuid): string {
        expect($web->userinfo['status'] === 200 && text(json($web->userinfo['body']), 'sub') === $uuid, 'the userinfo endpoint does not answer with sub for the access token');
        $introspection = json($web->introspection['body']);
        expect(field($introspection, 'active') === true && field($introspection, 'aud') === 'web' && field($introspection, 'client_id') === 'web', 'introspection by web does not report an active token of web');

        return 'the userinfo endpoint answers sub for the access token; introspection by web reports it active, with aud and client_id web';
    },
    'second client' => static function () use ($base, $web, $second, $jwks, $foreignIntrospection, $uuid): string {
        verify($second->access, $jwks);
        foreach ([$second->access->claims, $second->id->claims] as $claims) {
            expect(text($claims, 'iss') === $base . '/' && text($claims, 'sub') === $uuid, 'the second client gets another iss or sub');
            expect(field($claims, 'aud') === SECOND, sprintf('aud of the second client is %s', encode(field($claims, 'aud'))));
        }
        expect(field($second->access->claims, 'azp') === SECOND, 'azp of the second client is not its client id');
        expect(field(json($foreignIntrospection['body']), 'active') === false, 'web can introspect the token of another client');
        expect($second->userinfo['status'] === 200, 'the userinfo endpoint refuses the token of the second client');
        expect(field($web->access->claims, 'aud') !== field($second->access->claims, 'aud'), 'both clients get the same aud');

        return 'another client gets the same iss and sub, aud and azp its own client id, never a list; the JWKS of web verifies it, the userinfo endpoint accepts it, introspection by web calls it inactive';
    },
    'default modes' => static function () use ($base, $default, $hashedId): string {
        $issuer = sprintf('%s/application/o/%s/', $base, DEFAULT_MODES);
        foreach ([$default->access->claims, $default->id->claims] as $claims) {
            expect(text($claims, 'iss') === $issuer, sprintf('iss in the default issuer mode is %s', text($claims, 'iss')));
            expect(text($claims, 'sub') === $hashedId && preg_match('/^[0-9a-f]{64}$/', $hashedId) === 1, sprintf('sub in the default subject mode is %s, expected the hashed id %s', text($claims, 'sub'), $hashedId));
        }

        return sprintf('by default iss is %s and sub the hashed user id, 64 hexadecimal digits', $issuer);
    },
    'fixtures' => static function () use ($web, $default, $uuid, $hashedId, $write): string {
        $values = [$uuid => '{UUID of alice}', $hashedId => '{hashed id of alice}'];

        return implode('; ', [
            compare('target.json', describe($web, $values), $write),
            compare('default.json', describe($default, $values), $write),
        ]);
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

if ($failures > 0) {
    printf("== %d check(s) failed\n", $failures);
    exit(1);
}
echo "== all checks passed\n";
