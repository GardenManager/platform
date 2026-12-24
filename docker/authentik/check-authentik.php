<?php

declare(strict_types=1);

// Checks the authentik of development as a service sees it, from a container of the dev base image:
//   php check-authentik.php, with AUTHENTIK_URL, AUTHENTIK_TOKEN, WEB_OIDC_CLIENT_SECRET, DEV_USER_PASSWORD and
//   <SERVICE>_SERVICE_CLIENT_SECRET of each of SERVICES set.
// Nothing waits: after `make up` everything has to be in place.

require __DIR__ . '/api.php';

const SCOPES = ['email', 'offline_access', 'openid', 'profile'];
const SERVICES = ['identity', 'audit', 'notification'];
/** The identifier of the app password that the check gives bob and deletes again. */
const APP_PASSWORD = 'service-client-check';
const MEMBERS = ['gm-users' => ['alice', 'bob'], 'gm-admins' => ['alice']];

/**
 * @return array<string, array<mixed>> the enabled instances by path
 */
function blueprints(Client $api): array
{
    $instances = instances($api);
    $failed = unsuccessful($instances);
    expect($failed === '', sprintf('not successful: %s', $failed));

    return $instances;
}

function checkBlueprints(Client $api): string
{
    return sprintf('all %d enabled blueprint instances are successful, %s among them', count(blueprints($api)), implode(' and ', BLUEPRINTS));
}

function checkDiscovery(string $base): string
{
    $client = new Client($base);
    $url = $base . '/application/o/web/.well-known/openid-configuration';
    $discovery = $client->get($url);
    $issuer = text($discovery, 'issuer');
    expect($issuer === $base . '/', sprintf('the issuer is %s, expected %s/ (issuer mode global)', $issuer, $base));
    foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint', 'jwks_uri', 'end_session_endpoint'] as $endpoint) {
        $value = text($discovery, $endpoint);
        expect(str_starts_with($value, $base . '/'), sprintf('%s is %s, outside %s', $endpoint, $value, $base));
    }
    $keys = nested($client->get(text($discovery, 'jwks_uri')), 'keys');
    $algorithms = array_map(static fn(mixed $key): string => is_array($key) ? text($key, 'alg') : '?', $keys);
    expect($algorithms !== [] && array_unique($algorithms) === ['RS256'], sprintf('the JWKS has the algorithms [%s], expected RS256', implode(', ', $algorithms)));

    return sprintf('%s is served with a trusted certificate: issuer %s, %d RS256 signing key(s)', $url, $issuer, count($keys));
}

function checkApplication(Client $api): string
{
    $application = one($api, '/api/v3/core/applications/?slug=web');
    $provider = one($api, '/api/v3/providers/oauth2/?name=web');
    expect(field($application, 'provider') === field($provider, 'pk'), 'the application web does not use the provider web');
    $expected = [
        'client_type' => 'confidential',
        'client_id' => 'web',
        'client_secret' => env('WEB_OIDC_CLIENT_SECRET'),
        'grant_types' => ['authorization_code', 'refresh_token'],
        'issuer_mode' => 'global',
        'sub_mode' => 'user_uuid',
        'access_token_validity' => 'minutes=5',
        'redirect_uris' => [
            ['matching_mode' => 'regex', 'url' => '^https://app\.gm\.localtest\.me/.*$', 'redirect_uri_type' => 'authorization'],
            ['matching_mode' => 'strict', 'url' => 'https://app.gm.localtest.me/signed-out', 'redirect_uri_type' => 'logout'],
        ],
    ];
    foreach ($expected as $key => $value) {
        expect(field($provider, $key) === $value, sprintf('the provider has %s %s, expected %s', $key, json_encode(field($provider, $key)), json_encode($value)));
    }
    expect(is_string(field($provider, 'signing_key')), 'the provider has no signing key');
    $invalidation = one($api, '/api/v3/flows/instances/?slug=default-invalidation-flow');
    expect(field($provider, 'invalidation_flow') === field($invalidation, 'pk'), 'a logout of web does not run default-invalidation-flow, which ends the session at authentik');
    $scopes = array_map(
        static fn(mixed $mapping): string => text($api->get(sprintf('/api/v3/propertymappings/provider/scope/%s/', is_string($mapping) ? $mapping : '?')), 'scope_name'),
        nested($provider, 'property_mappings'),
    );
    sort($scopes);
    expect($scopes === SCOPES, sprintf('the provider has the scopes [%s], expected [%s]', implode(', ', $scopes), implode(', ', SCOPES)));

    return sprintf(
        'the application web uses the confidential OIDC provider web: issuer mode global, subject mode user UUID, scopes %s',
        implode(', ', $scopes),
    );
}

/**
 * The client of each service, and the token it gets with the client credentials grant.
 */
function checkServices(Client $api, string $base): string
{
    foreach (SERVICES as $service) {
        $clientId = 'service-' . $service;
        $secret = env(strtoupper($service) . '_SERVICE_CLIENT_SECRET');
        $provider = one($api, '/api/v3/providers/oauth2/?name=' . $clientId);
        expect(field(one($api, '/api/v3/core/applications/?slug=' . $clientId), 'provider') === field($provider, 'pk'), sprintf('the application %s does not use its provider', $clientId));
        foreach (['client_type' => 'confidential', 'client_id' => $clientId, 'grant_types' => ['client_credentials'], 'redirect_uris' => [], 'property_mappings' => []] as $key => $value) {
            expect(field($provider, $key) === $value, sprintf('%s has %s %s, expected %s', $clientId, $key, json_encode(field($provider, $key)), json_encode($value)));
        }
        $answer = new Client($base)->form('/application/o/token/', ['grant_type' => 'client_credentials'], ['Authorization: Basic ' . base64_encode($clientId . ':' . $secret)]);
        $claims = json_decode((string) base64_decode(strtr(explode('.', text($answer, 'access_token'))[1] ?? '', '-_', '+/'), true), true);
        $claims = is_array($claims) ? array_intersect_key($claims, ['iss' => true, 'aud' => true, 'azp' => true, 'email' => true, 'groups' => true]) : [];
        ksort($claims);
        expect($claims === ['aud' => $clientId, 'azp' => $clientId, 'iss' => $base . '/'], sprintf('the token of %s has the claims %s', $clientId, json_encode($claims)));
        expect(field($answer, 'expires_in') === 300, sprintf('the token of %s lives %s s', $clientId, json_encode(field($answer, 'expires_in'))));
    }

    return sprintf('the confidential clients of %s take the client credentials grant only and get a JWT of the issuer of web that names their client and no person', implode(', ', SERVICES));
}

/**
 * Authentik takes the name and an app password of a user in place of the client secret; the policy of each application
 * has to refuse them.
 */
function checkAppPasswords(Client $api, string $base): string
{
    $key = bin2hex(random_bytes(32));
    $path = '/api/v3/core/tokens/' . APP_PASSWORD . '/';
    if (lookup($api, '/api/v3/core/tokens/?identifier=' . APP_PASSWORD) !== []) {
        $api->delete($path);
    }
    $api->post('/api/v3/core/tokens/', ['identifier' => APP_PASSWORD, 'intent' => 'app_password', 'user' => field(one($api, '/api/v3/core/users/?username=bob'), 'pk')]);
    try {
        $set = $api->request('POST', $path . 'set_key/', json_encode(['key' => $key], JSON_THROW_ON_ERROR), ['Content-Type: application/json']);
        expect($set['status'] === 204, sprintf('setting the app password of bob answered %d: %s', $set['status'], substr($set['body'], 0, 200)));
        foreach (SERVICES as $service) {
            $answer = new Client($base)->request('POST', '/application/o/token/', http_build_query(['grant_type' => 'client_credentials', 'client_id' => 'service-' . $service, 'username' => 'bob', 'password' => $key]), ['Content-Type: application/x-www-form-urlencoded']);
            expect($answer['status'] === 400 && !str_contains($answer['body'], 'access_token'), sprintf('bob gets a token of service-%s with an app password: the token endpoint answered %d', $service, $answer['status']));
        }
    } finally {
        $api->delete($path);
    }

    return 'bob gets no token of a service with an app password of his own';
}

function checkUsers(Client $api): string
{
    $users = [];
    foreach (['alice', 'bob'] as $username) {
        $user = one($api, '/api/v3/core/users/?username=' . $username);
        expect(field($user, 'is_active') === true && field($user, 'type') === 'internal', sprintf('%s is not an active internal user', $username));
        expect(field($user, 'email') === $username . '@example.com', sprintf('%s has the email %s', $username, text($user, 'email')));
        $users[$username] = field($user, 'pk');
    }
    foreach (MEMBERS as $name => $members) {
        $group = one($api, '/api/v3/core/groups/?name=' . $name);
        $found = array_map(static function (mixed $pk) use ($users): string {
            $username = array_search($pk, $users, true);

            return is_string($username) ? $username : sprintf('the user with pk %s', json_encode($pk));
        }, nested($group, 'users'));
        sort($found);
        expect($found === $members, sprintf('the group %s has the members %s, expected %s', $name, implode(', ', $found), implode(', ', $members)));
    }

    return 'the users alice and bob exist, alice in gm-users and gm-admins, bob in gm-users';
}

/**
 * The objects the blueprints manage, as the API shows them.
 */
function snapshot(Client $api): string
{
    $paths = [
        '/api/v3/core/applications/?slug=web',
        '/api/v3/providers/oauth2/?name=web',
        ...array_merge(...array_map(static fn(string $service): array => ['/api/v3/core/applications/?slug=service-' . $service, '/api/v3/providers/oauth2/?name=service-' . $service], SERVICES)),
        '/api/v3/core/users/?username=alice',
        '/api/v3/core/users/?username=bob',
        '/api/v3/core/groups/?name=gm-users',
        '/api/v3/core/groups/?name=gm-admins',
    ];

    return json_encode(array_map(static fn(string $path): array => one($api, $path), $paths), JSON_THROW_ON_ERROR);
}



function checkReapply(Client $api): string
{
    $instances = blueprints($api);
    $before = snapshot($api);
    foreach (BLUEPRINTS as $path) {
        $problems = apply($api, text($instances[$path], 'pk'));
        expect($problems === [], sprintf('applying %s again reported %s', $path, implode('; ', $problems)));
    }
    $after = blueprints($api);
    foreach (BLUEPRINTS as $path) {
        expect(field($after[$path], 'status') === 'successful', sprintf('%s is %s after applying it again', $path, text($after[$path], 'status')));
    }
    expect(snapshot($api) === $before, 'applying the blueprints again changed the application, the provider, the users or the groups');

    return sprintf('applying %s again reports no warning and changes nothing', implode(' and ', BLUEPRINTS));
}

function checkWorker(Client $api): string
{
    $workers = $api->get('/api/v3/tasks/workers/');
    expect($workers !== [], 'no worker is connected');
    foreach ($workers as $worker) {
        expect(is_array($worker) && field($worker, 'version_matching') === true, sprintf('a worker runs another version: %s', json_encode($worker)));
    }
    $first = $workers[0] ?? null;

    return sprintf('%d worker(s) connected, version %s', count($workers), is_array($first) ? text($first, 'version') : '?');
}

function checkLogin(string $base): string
{
    foreach (['alice', 'bob'] as $username) {
        $browser = new Client($base);
        $stage = signIn($browser, $username, env('DEV_USER_PASSWORD'));
        expect(field($stage, 'component') === 'xak-flow-redirect', sprintf('%s is not signed in: %s', $username, substr(json_encode($stage, JSON_THROW_ON_ERROR), 0, 300)));
        $me = text(nested($browser->get('/api/v3/core/users/me/'), 'user'), 'username');
        expect($me === $username, sprintf('signed in as %s, the session belongs to %s', $username, $me));
    }
    $stage = signIn(new Client($base), 'alice', 'not-' . env('DEV_USER_PASSWORD'));
    expect(field($stage, 'component') === 'ak-stage-password', 'alice signs in with a wrong password');

    return 'alice and bob sign in through the default authentication flow with DEV_USER_PASSWORD; a wrong password is refused';
}

$base = rtrim(env('AUTHENTIK_URL'), '/');
$api = new Client($base, env('AUTHENTIK_TOKEN'));
$checks = [
    'discovery' => static fn(): string => checkDiscovery($base),
    'application and provider' => static fn(): string => checkApplication($api),
    'clients of the services' => static fn(): string => checkServices($api, $base),
    'app passwords and the clients of the services' => static fn(): string => checkAppPasswords($api, $base),
    'users and groups' => static fn(): string => checkUsers($api),
    'blueprints' => static fn(): string => checkBlueprints($api),
    'blueprints applied again' => static fn(): string => checkReapply($api),
    'worker' => static fn(): string => checkWorker($api),
    'login' => static fn(): string => checkLogin($base),
];

echo "== authentik seen from a service container\n";
$failures = 0;
foreach ($checks as $name => $check) {
    try {
        printf("ok    %s\n", $check());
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
