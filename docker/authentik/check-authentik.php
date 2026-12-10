<?php

declare(strict_types=1);

// Checks the authentik of development as a service sees it, from a container of the dev base image:
//   php < check-authentik.php, with AUTHENTIK_URL, AUTHENTIK_TOKEN, WEB_OIDC_CLIENT_SECRET and DEV_USER_PASSWORD set.

const BLUEPRINTS = ['custom/users.yaml', 'custom/web.yaml'];
const SCOPES = ['email', 'offline_access', 'openid', 'profile'];
const MEMBERS = ['gm-users' => ['alice', 'bob'], 'gm-admins' => ['alice']];

function env(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException(sprintf('%s is not set', $name));
    }

    return $value;
}

/**
 * An HTTP client with its own cookies; every response must be JSON.
 */
final class Client
{
    private readonly CurlHandle $curl;

    public function __construct(
        private readonly string $base,
        private readonly ?string $token = null,
    ) {
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_COOKIEFILE => '',
        ]);
    }

    /**
     * @return array<mixed>
     */
    public function get(string $path): array
    {
        curl_setopt($this->curl, CURLOPT_HTTPGET, true);

        return $this->send('GET', $path, []);
    }

    /**
     * A POST answered by a redirect continues as a GET, as in a browser.
     *
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    public function post(string $path, array $body = []): array
    {
        curl_setopt_array($this->curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        ]);

        return $this->send('POST', $path, ['Content-Type: application/json']);
    }

    /**
     * @param list<string> $headers
     *
     * @return array<mixed>
     */
    private function send(string $method, string $path, array $headers): array
    {
        $url = str_starts_with($path, 'https://') ? $path : $this->base . $path;
        if ($url === '') {
            throw new RuntimeException('no URL to request');
        }
        $headers[] = 'Accept: application/json';
        if ($this->token !== null) {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }
        curl_setopt_array($this->curl, [CURLOPT_URL => $url, CURLOPT_HTTPHEADER => $headers]);
        $body = curl_exec($this->curl);
        if (!is_string($body)) {
            throw new RuntimeException(sprintf('%s %s failed: %s', $method, $url, curl_error($this->curl)));
        }
        $status = curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status > 299) {
            throw new RuntimeException(sprintf('%s %s answered %d: %s', $method, $url, $status, substr($body, 0, 200)));
        }
        $answer = json_decode($body, true);
        if (!is_array($answer)) {
            throw new RuntimeException(sprintf('%s %s did not answer with JSON: %s', $method, $url, substr($body, 0, 200)));
        }

        return $answer;
    }
}

/**
 * @param array<mixed> $array
 */
function field(array $array, string $key): mixed
{
    if (!array_key_exists($key, $array)) {
        throw new RuntimeException(sprintf('no "%s" in %s', $key, substr(json_encode($array, JSON_THROW_ON_ERROR), 0, 200)));
    }

    return $array[$key];
}

/**
 * @param array<mixed> $array
 */
function text(array $array, string $key): string
{
    $value = field($array, $key);
    if (!is_string($value)) {
        throw new RuntimeException(sprintf('"%s" is %s, not a string', $key, var_export($value, true)));
    }

    return $value;
}

/**
 * @param array<mixed> $array
 *
 * @return array<mixed>
 */
function nested(array $array, string $key): array
{
    $value = field($array, $key);
    if (!is_array($value)) {
        throw new RuntimeException(sprintf('"%s" is %s, not an array', $key, var_export($value, true)));
    }

    return $value;
}

/**
 * The results of an API list request that must find exactly one object.
 *
 * @return array<mixed>
 */
function one(Client $api, string $path): array
{
    $results = nested($api->get($path), 'results');
    if (count($results) !== 1 || !is_array($results[0])) {
        throw new RuntimeException(sprintf('%d objects at %s, expected one', count($results), $path));
    }

    return $results[0];
}

/**
 * @return array<mixed>
 */
function lookup(Client $api, string $path): array
{
    return nested($api->get($path), 'results');
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Waits until no blueprint instance is pending; the worker applies them after it starts.
 *
 * @return array<string, array<mixed>> the instances by path
 */
function blueprints(Client $api): array
{
    $deadline = time() + 180;
    while (true) {
        $instances = [];
        foreach (lookup($api, '/api/v3/managed/blueprints/?page_size=500') as $instance) {
            if (is_array($instance) && field($instance, 'enabled') === true) {
                $instances[text($instance, 'path')] = $instance;
            }
        }
        $pending = array_filter($instances, static fn(array $instance): bool => field($instance, 'status') !== 'successful');
        if ($pending === [] || time() > $deadline) {
            break;
        }
        sleep(2);
    }
    expect($pending === [], sprintf('not successful after 180 s: %s', implode(', ', array_map(
        static fn(array $instance): string => sprintf('%s (%s)', text($instance, 'path'), text($instance, 'status')),
        $pending,
    ))));
    foreach (BLUEPRINTS as $path) {
        expect(isset($instances[$path]), sprintf('no blueprint instance for %s', $path));
    }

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
            ['matching_mode' => 'regex', 'url' => '^https://app\.gm\.localtest\.me/.*$', 'redirect_uri_type' => 'logout'],
        ],
    ];
    foreach ($expected as $key => $value) {
        expect(field($provider, $key) === $value, sprintf('the provider has %s %s, expected %s', $key, json_encode(field($provider, $key)), json_encode($value)));
    }
    expect(is_string(field($provider, 'signing_key')), 'the provider has no signing key');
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
        '/api/v3/core/users/?username=alice',
        '/api/v3/core/users/?username=bob',
        '/api/v3/core/groups/?name=gm-users',
        '/api/v3/core/groups/?name=gm-admins',
    ];

    return json_encode(array_map(static fn(string $path): array => one($api, $path), $paths), JSON_THROW_ON_ERROR);
}

/**
 * @return array<mixed>|null
 */
function latestTask(Client $api, string $instance): ?array
{
    $tasks = lookup($api, sprintf('/api/v3/tasks/tasks/?rel_obj_id=%s&ordering=-mtime&page_size=1', $instance));

    return isset($tasks[0]) && is_array($tasks[0]) ? $tasks[0] : null;
}

/**
 * Applies a blueprint instance and returns the log events of the task above level info.
 *
 * @return list<string>
 */
function apply(Client $api, string $instance): array
{
    $before = latestTask($api, $instance);
    $api->post(sprintf('/api/v3/managed/blueprints/%s/apply/', $instance));
    $deadline = time() + 60;
    do {
        usleep(250_000);
        $task = latestTask($api, $instance);
        $finished = $task !== null
            && ($before === null || field($task, 'message_id') !== field($before, 'message_id'))
            && in_array(field($task, 'state'), ['done', 'rejected'], true);
    } while (!$finished && time() < $deadline);
    if (!$finished) {
        throw new RuntimeException('the apply task did not finish within 60 s');
    }
    expect(field($task, 'state') === 'done', sprintf('the apply task ended as %s', text($task, 'state')));

    $problems = [];
    foreach (nested($task, 'logs') as $log) {
        if (is_array($log) && !in_array(field($log, 'log_level'), ['debug', 'info'], true)) {
            $problems[] = sprintf('%s: %s', text($log, 'log_level'), text($log, 'event'));
        }
    }

    return $problems;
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
    $first = $workers[0];

    return sprintf('%d worker(s) connected, version %s', count($workers), is_array($first) ? text($first, 'version') : '?');
}

/**
 * Signs in through the default authentication flow, as the login page does.
 *
 * @return array<mixed> the last answer of the flow executor
 */
function signIn(Client $browser, string $username, string $password): array
{
    $flow = '/api/v3/flows/executor/default-authentication-flow/?query=';
    $stage = $browser->get($flow);
    expect(field($stage, 'component') === 'ak-stage-identification', sprintf('the flow starts with %s', json_encode(field($stage, 'component'))));
    $stage = $browser->post($flow, ['component' => 'ak-stage-identification', 'uid_field' => $username]);
    expect(field($stage, 'component') === 'ak-stage-password', sprintf('after the username of %s the flow asks for %s', $username, json_encode(field($stage, 'component'))));

    return $browser->post($flow, ['component' => 'ak-stage-password', 'password' => $password]);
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
    'blueprints' => static fn(): string => checkBlueprints($api),
    'discovery' => static fn(): string => checkDiscovery($base),
    'application and provider' => static fn(): string => checkApplication($api),
    'users and groups' => static fn(): string => checkUsers($api),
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
