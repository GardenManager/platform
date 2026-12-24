<?php

declare(strict_types=1);

// Pins the authentication events of the authentik of development, from a container of the dev base image:
//   php check-events.php [--write], with AUTHENTIK_URL, AUTHENTIK_TOKEN, WEB_OIDC_CLIENT_SECRET and DEV_USER_PASSWORD set.
// It signs alice in and out through the client web and fails two logins, while authentik posts each event to this
// container through two temporary webhooks. The events are checked, normalized and compared with events/*.json; --write
// writes them. Everything it creates at authentik is deleted again.

require __DIR__ . '/api.php';

const NAME = 'event-check';
const ACTIONS = ['login', 'login_failed', 'logout'];
const FLOW = '/api/v3/flows/executor/default-authentication-flow/?query=';
const REDIRECT_URI = 'https://app.gm.localtest.me/oidc/callback';
const SIGNED_OUT = 'https://app.gm.localtest.me/signed-out';
const PORT = 8080;
const SECONDS = 20;
/** What somebody types who has no account, which may as well be a password in the wrong field. */
const TYPED = 'typed-into-the-username-field';
const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
/** The least an adapter needs; the subject is the UUID of the user, which the event itself does not hold. */
const MINIMAL = <<<'PYTHON'
    event = notification.event
    user = ak_user_by(pk=event.user["pk"]) if event.user.get("pk") else None
    return {
        "id": str(event.pk),
        "action": event.action,
        "created": event.created.isoformat(),
        "subject": str(user.uuid) if user else None,
    }
    PYTHON;

/**
 * Takes the webhooks that authentik posts to this container.
 */
final class Receiver
{
    /** @var resource */
    private $socket;

    public function __construct()
    {
        $socket = stream_socket_server('tcp://0.0.0.0:' . PORT);
        expect(is_resource($socket), 'cannot listen for the webhooks');
        $this->socket = $socket;
    }

    /**
     * The next webhook, answered with the status, or null when none comes in time.
     *
     * @return array{path: string, body: array<mixed>}|null
     */
    public function next(float $seconds, int $status = 200): ?array
    {
        $connection = $seconds > 0 ? @stream_socket_accept($this->socket, $seconds) : false;
        if ($connection === false) {
            return null;
        }
        stream_set_timeout($connection, 5);
        $head = '';
        while (is_string($line = fgets($connection)) && trim($line) !== '') {
            $head .= $line;
        }
        $length = preg_match('/^content-length:\s*(\d+)/im', $head, $match) === 1 ? (int) $match[1] : 0;
        $body = $length > 0 ? stream_get_contents($connection, $length) : '';
        fwrite($connection, sprintf("HTTP/1.1 %d Answer\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", $status));
        fclose($connection);
        $json = json_decode((string) $body, true);
        expect(preg_match('/^POST (\S+) /', $head, $match) === 1 && is_array($json), 'a webhook is no POST of a JSON object');

        return ['path' => $match[1], 'body' => $json];
    }
}

function encode(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * Deletes what a run creates, also what a killed one left.
 */
function deleteTemporary(Client $api): void
{
    $lists = [
        '/api/v3/events/rules/' => [NAME],
        '/api/v3/events/transports/' => [NAME . '-default', NAME . '-minimal'],
        '/api/v3/policies/event_matcher/' => array_map(static fn(string $action): string => NAME . '-' . $action, ACTIONS),
        '/api/v3/propertymappings/notification/' => [NAME],
    ];
    foreach ($lists as $list => $names) {
        foreach ($names as $name) {
            foreach (lookup($api, $list . '?name=' . $name) as $object) {
                $api->delete(sprintf('%s%s/', $list, is_array($object) ? text($object, 'pk') : '?'));
            }
        }
    }
    deleteUser($api);
}

/**
 * A browser of its own, each request of which belongs to the trace TRACE_ID.
 */
function browser(string $base): Client
{
    return new Client($base, null, [sprintf('traceparent: 00-%s-00f067aa0ba902b7-01', TRACE_ID)]);
}

function deleteUser(Client $api): void
{
    foreach (lookup($api, '/api/v3/core/users/?username=' . NAME) as $user) {
        $api->delete(sprintf('/api/v3/core/users/%s/', encode(is_array($user) ? field($user, 'pk') : null)));
    }
}

/**
 * Creates a notification rule that posts the events of ACTIONS caused from this address, once with the default body and
 * once with the body of MINIMAL.
 *
 * @return string the id of the minimal transport
 */
function createWebhooks(Client $api, string $address): string
{
    $mapping = $api->post('/api/v3/propertymappings/notification/', ['name' => NAME, 'expression' => MINIMAL]);
    $transports = [];
    foreach (['default' => null, 'minimal' => field($mapping, 'pk')] as $kind => $body) {
        $transport = $api->post('/api/v3/events/transports/', [
            'name' => NAME . '-' . $kind,
            'mode' => 'webhook',
            'webhook_url' => sprintf('http://%s:%d/%s', $address, PORT, $kind),
            'webhook_mapping_body' => $body,
            // Otherwise every member of the group gets a webhook of their own.
            'send_once' => true,
        ]);
        $transports[$kind] = text($transport, 'pk');
    }
    $rule = $api->post('/api/v3/events/rules/', [
        'name' => NAME,
        'severity' => 'notice',
        'transports' => array_values($transports),
        'destination_group' => field(one($api, '/api/v3/core/groups/?name=' . rawurlencode('authentik Admins')), 'pk'),
    ]);
    foreach (ACTIONS as $order => $action) {
        $policy = $api->post('/api/v3/policies/event_matcher/', ['name' => NAME . '-' . $action, 'action' => $action, 'client_ip' => $address]);
        $api->post('/api/v3/policies/bindings/', ['policy' => field($policy, 'pk'), 'target' => field($rule, 'pk'), 'order' => $order, 'enabled' => true]);
    }

    return $transports['minimal'];
}

/**
 * The events of these actions from this address since the given time, oldest first, of the newest 100, the most that
 * authentik puts on a page.
 *
 * @param list<string> $actions
 *
 * @return list<array<mixed>>
 */
function events(Client $api, string $address, string $since, array $actions): array
{
    $query = implode('&', array_map(static fn(string $action): string => 'actions=' . $action, $actions));
    $found = [];
    foreach (lookup($api, sprintf('/api/v3/events/events/?%s&client_ip=%s&ordering=-created&page_size=100', $query, $address)) as $event) {
        if (is_array($event) && strcmp(text($event, 'created'), $since) >= 0) {
            $found[] = $event;
        }
    }

    return array_reverse($found);
}

/**
 * The redirect of an authorization request of web.
 */
function authorize(Client $browser, string $verifier, string $state): string
{
    $answer = $browser->request('GET', '/application/o/authorize/?' . http_build_query([
        'client_id' => 'web',
        'response_type' => 'code',
        'redirect_uri' => REDIRECT_URI,
        'scope' => 'openid',
        'state' => $state,
        'nonce' => 'the-nonce',
        'code_challenge' => base64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ]), null, [], false);
    expect($answer['location'] !== null, sprintf('the authorization request answered %d without a redirect', $answer['status']));

    return $answer['location'];
}

/**
 * Signs alice in as a browser that web sent to authentik, a second time with the session authentik keeps, and out.
 */
function signInAndOut(string $base): void
{
    $browser = browser($base);
    $verifier = base64url(random_bytes(32));
    $flow = FLOW . rawurlencode((string) parse_url(authorize($browser, $verifier, 'first'), PHP_URL_QUERY));
    $browser->get($flow);
    $browser->post($flow, ['component' => 'ak-stage-identification', 'uid_field' => 'alice']);
    $stage = $browser->post($flow, ['component' => 'ak-stage-password', 'password' => env('DEV_USER_PASSWORD')]);
    expect(field($stage, 'component') === 'xak-flow-redirect', 'alice is not signed in');

    authorize($browser, $verifier, 'first');
    $callback = authorize($browser, $verifier, 'second');
    parse_str((string) parse_url($callback, PHP_URL_QUERY), $query);
    $code = $query['code'] ?? null;
    expect(str_starts_with($callback, REDIRECT_URI . '?') && is_string($code), 'the session of authentik does not answer a second login of web');
    $tokens = new Client($base)->form('/application/o/token/', [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => REDIRECT_URI,
        'code_verifier' => $verifier,
    ], ['Authorization: Basic ' . base64_encode('web:' . env('WEB_OIDC_CLIENT_SECRET'))]);

    $end = $browser->request('GET', '/application/o/web/end-session/?' . http_build_query([
        'id_token_hint' => text($tokens, 'id_token'),
        'post_logout_redirect_uri' => SIGNED_OUT,
        'state' => 'logout',
    ]), null, [], false);
    $stage = $browser->get('/api/v3/flows/executor/default-invalidation-flow/?query=' . rawurlencode((string) parse_url($end['location'] ?? '', PHP_URL_QUERY)));
    expect(field($stage, 'to') === SIGNED_OUT . '?state=logout', sprintf('the logout ends at %s', encode($stage['to'] ?? null)));
}

/**
 * @param array<mixed> $stage
 */
function expectRefused(array $stage, string $who): void
{
    expect(field($stage, 'component') === 'ak-stage-password' && isset($stage['response_errors']), sprintf('the login of %s is not refused', $who));
}

/**
 * Every event as the API answers it and as each webhook delivered it, without the values that differ between runs.
 *
 * @param array<mixed>                $event
 * @param array<string, array<mixed>> $webhooks by the kind of the transport
 *
 * @return array<mixed>
 */
function describe(array $event, array $webhooks, string $address, string $subject): array
{
    $lifetime = strtotime(text($event, 'expires')) - strtotime(text($event, 'created'));
    expect(abs($lifetime - 365 * 86400) <= 1, sprintf('the event is kept for %d s, not for 365 days', $lifetime));
    $context = nested($event, 'context');
    $request = nested($context, 'http_request');
    $stage = $context['stage'] ?? null;
    $challenge = is_array($request['args'] ?? null) ? $request['args']['code_challenge'] ?? null : null;
    $values = [
        text($event, 'pk') => '{event id}',
        rtrim(text($event, 'created'), 'Z') => '{timestamp}',
        text($event, 'expires') => '{timestamp in 365 days}',
        text(nested($event, 'brand'), 'pk') => '{id of the brand}',
        text($request, 'request_id') => '{request id}',
        $address => '{client address}',
        $subject => '{UUID of alice}',
    ];
    if (is_array($stage)) {
        $values[text($stage, 'pk')] = '{id of the stage}';
    }
    if (is_string($challenge)) {
        $values[$challenge] = '{code challenge}';
    }
    $sample = json_decode(strtr(encode(['events API' => $event, 'webhook with the default body' => $webhooks['default'], 'webhook with a mapping' => $webhooks['minimal']]), $values), true, flags: JSON_THROW_ON_ERROR);
    expect(is_array($sample) && is_array($sample['events API'] ?? null) && is_array($sample['events API']['user'] ?? null), 'the event is no object');
    if (is_int($sample['events API']['user']['pk'] ?? null)) {
        $sample['events API']['user']['pk'] = '{number of the user}';
    }
    // The device of the browser is known after the first run.
    array_walk_recursive($sample, static function (mixed &$value, int|string $key): void {
        if ($key === 'known_device') {
            $value = '{boolean}';
        } elseif (is_string($value)) {
            $value = preg_replace("/('known_device': )(True|False)/", '$1{boolean}', $value);
        }
    });

    return sorted($sample);
}

/**
 * @param array<mixed> $data
 *
 * @return array<mixed>
 */
function sorted(array $data): array
{
    ksort($data);

    return array_map(static fn(mixed $value): mixed => is_array($value) && !array_is_list($value) ? sorted($value) : $value, $data);
}

/**
 * @param array<mixed> $sample
 */
function compare(string $file, array $sample, bool $write): string
{
    $path = __DIR__ . '/events/' . $file;
    $expected = json_encode($sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    if ($write) {
        expect(file_put_contents($path, $expected) !== false, sprintf('cannot write %s', $path));

        return sprintf('wrote events/%s', $file);
    }
    $actual = file_get_contents($path);
    expect(is_string($actual), sprintf('cannot read %s', $path));
    if ($actual !== $expected) {
        $found = array_diff(explode("\n", $expected), explode("\n", $actual));
        $missing = array_diff(explode("\n", $actual), explode("\n", $expected));
        throw new RuntimeException(sprintf("events/%s differs: the event has\n%s\n  where the fixture has\n%s", $file, implode("\n", $found), implode("\n", $missing)));
    }

    return sprintf('events/%s', $file);
}

/**
 * Causes the four events and collects both webhooks of each.
 *
 * @return array<string, array{event: array<mixed>, webhooks: array<string, array<mixed>>}> by the name of the fixture
 */
function observe(Client $api, Receiver $receiver, string $base, string $address, string $since): array
{
    signInAndOut($base);
    expectRefused(signIn(browser($base), 'alice', 'not-' . env('DEV_USER_PASSWORD')), 'alice with a wrong password');
    expectRefused(signIn(browser($base), TYPED, 'any'), 'an unknown user');

    $events = events($api, $address, $since, ACTIONS);
    $actions = array_column($events, 'action');
    expect($actions === ['login', 'logout', 'login_failed', 'login_failed'], sprintf('the events are %s', encode($actions)));

    $webhooks = [];
    $deadline = microtime(true) + SECONDS;
    for ($count = 0; $count < 2 * count($events); ++$count) {
        $webhook = $receiver->next($deadline - microtime(true));
        expect($webhook !== null, sprintf('%d of %d webhooks arrived within %d s', $count, 2 * count($events), SECONDS));
        $webhooks[ltrim($webhook['path'], '/')][] = $webhook['body'];
    }
    $byId = array_column($webhooks['minimal'] ?? [], null, 'id');
    $observed = [];
    foreach (['login', 'logout', 'login-failed', 'login-failed-unknown-user'] as $index => $name) {
        $event = $events[$index];
        // The default body names no event, so its text has to tell which one it is.
        $request = text(nested(nested($event, 'context'), 'http_request'), 'request_id');
        $default = array_values(array_filter($webhooks['default'] ?? [], static fn(array $body): bool => str_contains(text($body, 'body'), $request)));
        $minimal = $byId[text($event, 'pk')] ?? null;
        expect(count($default) === 1 && is_array($minimal), sprintf('no single webhook of each kind for the event %s', $name));
        $observed[$name] = ['event' => $event, 'webhooks' => ['default' => $default[0], 'minimal' => $minimal]];
    }

    return $observed;
}

/**
 * Answers a webhook with a 500 and reads when authentik sends it again.
 */
function checkRetry(Client $api, Receiver $receiver, string $base, string $transport): string
{
    signIn(browser($base), TYPED, 'any');
    foreach ([1, 2] as $ignored) {
        expect($receiver->next(SECONDS, 500) !== null, 'the webhook to refuse did not arrive');
    }
    $path = sprintf('/api/v3/tasks/tasks/?rel_obj_id=%s&ordering=-mtime&page_size=1', $transport);
    for ($attempt = 0; $attempt < 20; ++$attempt) {
        $task = lookup($api, $path)[0] ?? null;
        if (is_array($task) && field($task, 'retries') === 1 && field($task, 'state') === 'queued') {
            $delay = strtotime(text($task, 'eta')) - time();
            expect($delay > 0 && $delay <= 60, sprintf('authentik sends the refused webhook again in %d s', $delay));

            return 'a webhook answered with a 500 is queued to be sent again within a minute';
        }
        usleep(250_000);
    }
    throw new RuntimeException(sprintf('the refused webhook is not queued again: %s', encode($task ?? null)));
}

/**
 * The events of a user go with the user.
 */
function checkDeletion(Client $api, Receiver $receiver, string $base): string
{
    $api->post('/api/v3/core/users/', ['username' => NAME, 'name' => 'Event Check', 'email' => NAME . '@example.com', 'type' => 'internal', 'path' => 'users']);
    expectRefused(signIn(browser($base), NAME, 'any'), NAME);
    // An unanswered webhook holds a thread of the worker, which also deletes the events.
    foreach ([1, 2] as $ignored) {
        expect($receiver->next(SECONDS) !== null, 'a webhook of the temporary user did not arrive');
    }
    $path = '/api/v3/events/events/?actions=login_failed&username=' . NAME;
    expect(count(lookup($api, $path)) === 1, 'the failed login of the temporary user is no event');
    deleteUser($api);
    for ($attempt = 0; $attempt < 40 && lookup($api, $path) !== []; ++$attempt) {
        usleep(250_000);
    }
    expect(lookup($api, $path) === [], 'the events of a deleted user are still there after 10 s');

    return 'authentik deletes the events of a user when the user is deleted';
}

/**
 * Runs a check and prints its result.
 *
 * @param Closure(): string $check
 *
 * @return int the number of failures, 0 or 1
 */
function report(string $name, Closure $check): int
{
    try {
        printf("ok    %s: %s\n", $name, $check());

        return 0;
    } catch (Throwable $exception) {
        printf("FAIL  %s: %s\n", $name, $exception->getMessage());

        return 1;
    }
}

$base = rtrim(env('AUTHENTIK_URL'), '/');
$options = getopt('', ['write']);
$write = is_array($options) && array_key_exists('write', $options);
$api = new Client($base, env('AUTHENTIK_TOKEN'));
$subject = text(one($api, '/api/v3/core/users/?username=alice'), 'uuid');
$address = gethostbyname((string) gethostname());
$since = gmdate('Y-m-d\TH:i:s');
$failures = 0;
echo "== the authentication events of authentik\n";
try {
    deleteTemporary($api);
    $receiver = new Receiver();
    $transport = createWebhooks($api, $address);
    $observed = observe($api, $receiver, $base, $address, $since);

    $failures += report('user', static function () use ($observed, $subject): string {
        foreach ($observed as $name => ['event' => $event, 'webhooks' => $webhooks]) {
            expect(!str_contains(encode($event), $subject), sprintf('the event %s holds the subject of alice', $name));
            expect(field($webhooks['minimal'], 'subject') === ($name === 'login-failed-unknown-user' ? null : $subject), sprintf('the mapping gives the event %s the subject %s', $name, encode($webhooks['minimal']['subject'] ?? null)));
            expect(count($webhooks['minimal']) === 4, sprintf('the mapping sends more than its four fields for %s', $name));
        }

        return 'an event names its user by number, username and email and never by the subject of the tokens, which a mapping of the webhook can add';
    });
    $failures += report('unknown user', static function () use ($observed): string {
        $user = nested($observed['login-failed-unknown-user']['event'], 'user');
        expect(field($user, 'pk') === null && field($user, 'username') === TYPED && field($user, 'email') === TYPED, sprintf('the unknown user is %s', encode($user)));
        expect(str_contains(text($observed['login-failed-unknown-user']['webhooks']['default'], 'body'), TYPED), 'the default webhook does not hold what was typed');

        return 'the failed login of an unknown user has no number and holds in clear what was typed into the username field, as the default webhook does';
    });
    $failures += report('secrets', static function () use ($observed): string {
        foreach (['login-failed', 'login-failed-unknown-user'] as $name) {
            expect(preg_match('/^\*+$/', text(nested($observed[$name]['event'], 'context'), 'password')) === 1, sprintf('the password of %s is not masked', $name));
        }
        $args = nested(nested(nested($observed['logout']['event'], 'context'), 'http_request'), 'args');
        expect(preg_match('/^\*+$/', text($args, 'id_token_hint')) === 1, 'the ID token of the logout is not masked');

        return 'the password of a failed login and the ID token of a logout are masked';
    });
    $authorized = events($api, $address, $since, ['authorize_application']);
    $failures += report('trace', static function () use ($observed, $authorized): string {
        expect(!str_contains(encode([$observed, $authorized]), TRACE_ID), 'an event holds the trace id of its request');
        $args = nested(nested(nested($observed['login']['event'], 'context'), 'http_request'), 'args');
        expect(field($args, 'state') === 'first', 'the login does not hold the state of the authorization request');

        return 'no event holds the trace id of its request; a login holds the state of the authorization request it answers';
    });
    $failures += report('login with the session of authentik', static function () use ($authorized): string {
        expect(count($authorized) === 2, sprintf('%d authorizations, expected 2', count($authorized)));

        return 'a login of web that the session of authentik answers is no login event, only another authorize_application';
    });
    foreach ($observed as $name => ['event' => $event, 'webhooks' => $webhooks]) {
        $failures += report('fixture', static fn(): string => compare($name . '.json', describe($event, $webhooks, $address, $subject), $write));
    }
    $failures += report('deletion', static fn(): string => checkDeletion($api, $receiver, $base));
    // Last, since the refused webhooks come again.
    $failures += report('retry', static fn(): string => checkRetry($api, $receiver, $base, $transport));
} catch (Throwable $exception) {
    printf("FAIL  events: %s\n", $exception->getMessage());
    ++$failures;
} finally {
    deleteTemporary($api);
}

if ($failures > 0) {
    printf("== %d check(s) failed\n", $failures);
    exit(1);
}
echo "== all checks passed\n";
