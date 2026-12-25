<?php

declare(strict_types=1);

// Checks the telemetry pipeline from a container of the dev base image, against the running stack:
//   php check-obs.php traces            the data sources of Grafana, one trace across web and identity for a login of
//                                       alice, the log lines of both services in VictoriaLogs by its trace id, no
//                                       token in either, the link from a log line to its trace, a new trace for a
//                                       request from outside, and the logs and metrics paths of the Collector
//   php check-obs.php stdout <service>  the standard output of a service on standard input: JSON lines with the
//                                       trace, span, tenant and principal of each
//   php check-obs.php worker            consecutive requests to web while it runs one worker thread, of one user
//                                       and then of another
//   php check-obs.php metrics           the checks of a request of identity and of requests to several of its worker
//                                       threads at once, each counted once in VictoriaMetrics
//   php check-obs.php measure <label>   the time a request to web takes on that thread
//   php check-obs.php token             prints an access token of alice
//   php check-obs.php measure-identity <label> [<p95>]
//                                       the time a request to identity that checks permissions takes on its one worker
//                                       thread, against the p95 without the SDK when it is given, with the access token
//                                       of alice on standard input, since nobody signs in at identity without the SDK
//   php check-obs.php rules             the recording rules of the checks, which vmalert wrote to VictoriaMetrics
//   php check-obs.php without-obs <p95> the time a request to web takes on that thread after thousands of requests,
//                                       against the p95 without the SDK, while web exports to a Collector without the
//                                       backends of obs
// with APP_URL, WEB_URL, API_URL, IDENTITY_URL, GRAFANA_URL, TRACES_URL, LOGS_URL, METRICS_URL, COLLECTOR_URL, AUTHENTIK_URL,
// DEV_USER_PASSWORD, VALKEY_HOST and WEB_TOKEN_KEY set. tests/obs/check-obs.sh runs it for `make test-obs`.

require '/docker/authentik/api.php';

const USER = 'alice';
const OTHER_USER = 'bob';
const SESSION_COOKIE = '__Host-gm_session';
const LINE_FIELDS = ['datetime', 'level', 'channel', 'message', 'trace_id', 'span_id', 'tenant_id', 'principal_id', 'context', 'extra'];
const SESSION_PREFIX = 'web:session:';
const TOKEN_PREFIX = 'web:tokens:';
const DATA_SOURCES = ['victoria-traces' => 'jaeger', 'victoria-traces-traceql' => 'tempo', 'victoria-logs' => 'victoriametrics-logs-datasource', 'victoria-metrics' => 'prometheus'];
/** Seconds a span may take from the end of its request until VictoriaTraces finds it. */
const ARRIVAL = 15.0;
/** Seconds a trace read by its id gains no span before it counts as whole. */
const WHOLE_AFTER = 2.0;
const MEASURED_REQUESTS = 200;
/** Requests to web before the measurement without obs: three times the exports a sending queue of the Collector holds. */
const WITHOUT_OBS_REQUESTS = 3000;
/** Milliseconds the p95 of a request may exceed the p95 without the SDK. */
const SDK_MARGIN = 25;
/** Requests to identity at once, and in all, whose checks have to add up in one series. */
const CONCURRENT_REQUESTS = 8;
const COUNTED_REQUESTS = 1000;
/** Seconds until a sample shows in a recording rule: the delay of vmalert, its interval and the export. */
const RULE_ARRIVAL = 75.0;

/**
 * Requests with their own cookies and no redirects followed; every request names itself in its User-Agent, by
 * which its trace is found again.
 */
final class Http
{
    private readonly CurlHandle $curl;

    public function __construct()
    {
        $curl = curl_init();
        expect($curl !== false, 'curl_init() failed');
        $this->curl = $curl;
        curl_setopt_array($this->curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => '']);
    }

    /**
     * @param list<string> $headers
     *
     * @return array{status: int, location: string|null, body: string, seconds: float}
     */
    public function request(string $method, string $url, string $agent, array $headers = [], ?string $body = null): array
    {
        $location = null;
        curl_setopt_array($this->curl, [
            CURLOPT_URL => $url,
            CURLOPT_USERAGENT => $agent,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $curl, string $header) use (&$location): int {
                if (preg_match('/^location:\s*(\S+)/i', $header, $match) === 1) {
                    $location = $match[1];
                }

                return strlen($header);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt_array($this->curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body ?? '']);
        } else {
            curl_setopt($this->curl, CURLOPT_HTTPGET, true);
        }
        $start = hrtime(true);
        $answer = curl_exec($this->curl);
        $seconds = (hrtime(true) - $start) / 1e9;
        expect(is_string($answer), sprintf('%s %s failed: %s', $method, $url, curl_error($this->curl)));

        return ['status' => curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), 'location' => $location, 'body' => $answer, 'seconds' => $seconds];
    }

    /**
     * @return array{status: int, location: string|null, body: string, seconds: float}
     */
    public function get(string $url, string $agent, string ...$headers): array
    {
        return $this->request('GET', $url, $agent, array_values($headers));
    }

    /**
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
 * @return array<mixed>
 */
function json(string $body, string $what): array
{
    $answer = json_decode($body, true);
    expect(is_array($answer), sprintf('%s did not answer with JSON: %s', $what, substr($body, 0, 200)));

    return $answer;
}

/**
 * The traces of the Jaeger API of VictoriaTraces for a query.
 *
 * @param array<string, string> $query
 *
 * @return list<array<mixed>>
 */
function traces(array $query): array
{
    $answer = new Http()->get(env('TRACES_URL') . '/select/jaeger/api/traces?' . http_build_query($query), 'check-obs');
    expect($answer['status'] === 200, sprintf('the Jaeger API answered %d: %s', $answer['status'], substr($answer['body'], 0, 200)));
    $data = json($answer['body'], 'the Jaeger API')['data'] ?? [];
    expect(is_array($data), 'the Jaeger API answered without data');

    return array_values(array_filter($data, is_array(...)));
}

/**
 * The one trace of a request of $service, found by the User-Agent it was sent with, once VictoriaTraces has it.
 *
 * @return array{trace: array<mixed>, seconds: float}
 */
function traceOf(string $service, string $agent, float $timeout = ARRIVAL): array
{
    $start = hrtime(true);
    do {
        $found = traces(['service' => $service, 'tags' => json_encode(['user_agent.original' => $agent], JSON_THROW_ON_ERROR), 'limit' => '20']);
        $seconds = (hrtime(true) - $start) / 1e9;
        if ($found !== []) {
            expect(count($found) === 1, sprintf('%d traces of %s carry the User-Agent %s', count($found), $service, $agent));

            return ['trace' => $found[0], 'seconds' => $seconds];
        }
        usleep(200_000);
    } while ($seconds < $timeout);

    throw new RuntimeException(sprintf('VictoriaTraces found no trace of %s with the User-Agent %s within %.0f s', $service, $agent, $timeout));
}

/**
 * A trace that a search found, read again by its id until it holds at least the spans of the search and gains none
 * for WHOLE_AFTER seconds: a search can find a trace before all of its spans arrived.
 *
 * @param array<mixed> $searched
 *
 * @return array<mixed>
 */
function wholeTrace(array $searched): array
{
    $traceId = (string) ($searched['traceID'] ?? '');
    $minimum = count(spans($searched));
    $count = -1;
    $since = microtime(true);
    $deadline = $since + ARRIVAL;
    do {
        $answer = new Http()->get(env('TRACES_URL') . '/select/jaeger/api/traces/' . $traceId, 'check-obs');
        $trace = $answer['status'] === 200 ? (json($answer['body'], 'the Jaeger API')['data'][0] ?? null) : null;
        $spans = is_array($trace) ? count(spans($trace)) : 0;
        if ($spans !== $count) {
            $count = $spans;
            $since = microtime(true);
        } elseif (is_array($trace) && $spans >= $minimum && microtime(true) - $since >= WHOLE_AFTER) {
            return $trace;
        }
        usleep(250_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException(sprintf('VictoriaTraces holds %d spans of the trace %s by its id, a search found %d; the count last changed %.1f s before the deadline', $count, $traceId, $minimum, $deadline - $since));
}

/**
 * The spans of a trace of the Jaeger API, each with its service and its tags by key.
 *
 * @param array<mixed> $trace
 *
 * @return list<array{id: string, name: string, service: string, parent: string|null, tags: array<string, mixed>}>
 */
function spans(array $trace): array
{
    $processes = is_array($trace['processes'] ?? null) ? $trace['processes'] : [];
    $spans = [];
    foreach (is_array($trace['spans'] ?? null) ? $trace['spans'] : [] as $span) {
        expect(is_array($span), 'a span is not an object');
        $tags = [];
        foreach (is_array($span['tags'] ?? null) ? $span['tags'] : [] as $tag) {
            if (is_array($tag) && is_string($tag['key'] ?? null)) {
                $tags[$tag['key']] = $tag['value'] ?? null;
            }
        }
        $parent = null;
        foreach (is_array($span['references'] ?? null) ? $span['references'] : [] as $reference) {
            if (is_array($reference) && ($reference['refType'] ?? null) === 'CHILD_OF') {
                $parent = (string) ($reference['spanID'] ?? '');
            }
        }
        $process = $processes[$span['processID'] ?? ''] ?? [];
        $spans[] = [
            'id' => (string) ($span['spanID'] ?? ''),
            'name' => (string) ($span['operationName'] ?? ''),
            'service' => is_array($process) ? (string) ($process['serviceName'] ?? '') : '',
            'parent' => $parent,
            'tags' => $tags,
        ];
    }

    return $spans;
}

/**
 * @param list<array{id: string, name: string, service: string, parent: string|null, tags: array<string, mixed>}> $spans
 *
 * @return list<array{id: string, name: string, service: string, parent: string|null, tags: array<string, mixed>}>
 */
function servers(array $spans, ?string $service = null): array
{
    return array_values(array_filter($spans, static fn(array $span): bool => ($span['tags']['span.kind'] ?? null) === 'server'
        && ($service === null || $span['service'] === $service)));
}

/**
 * Checks that a trace holds spans of web and identity, and that identity serves a call web made in it.
 *
 * @param array<mixed> $trace
 */
function expectWebCallsIdentity(array $trace, string $what): void
{
    $spans = spans($trace);
    $services = array_unique(array_column($spans, 'service'));
    sort($services);
    expect($services === ['identity', 'web'], sprintf('the trace of %s has spans of %s, not of web and identity', $what, implode(', ', $services)));
    $byId = array_column($spans, null, 'id');
    $identity = servers($spans, 'identity');
    expect($identity !== [], sprintf('the trace of %s has no server span of identity', $what));
    foreach ($identity as $server) {
        $caller = $byId[$server['parent'] ?? ''] ?? null;
        expect($caller !== null && $caller['service'] === 'web' && ($caller['tags']['span.kind'] ?? null) === 'client', sprintf('the span %s of identity in the trace of %s is no child of a call of web', $server['name'], $what));
    }
    expect(count(servers($spans, 'web')) === 1, sprintf('the trace of %s has not exactly one server span of web', $what));
}

/**
 * The tokens web stored for a session, decrypted as web encrypts them.
 *
 * @return list<string>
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
    expect(is_string($plaintext), sprintf('the value under %s does not decrypt', $name));
    $tokens = json($plaintext, 'the token store');
    $values = [];
    foreach (['access_token', 'id_token', 'refresh_token'] as $kind) {
        expect(is_string($tokens[$kind] ?? null) && $tokens[$kind] !== '', sprintf('the token store holds no %s', $kind));
        $values[] = $tokens[$kind];
    }

    return $values;
}

/**
 * A Grafana API answer for the anonymous viewer.
 *
 * @return array<mixed>
 */
function grafana(string $path, ?array $body = null): array
{
    $http = new Http();
    $answer = $body === null
        ? $http->get(env('GRAFANA_URL') . $path, 'check-obs')
        : $http->request('POST', env('GRAFANA_URL') . $path, 'check-obs', ['Content-Type: application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    expect($answer['status'] === 200, sprintf('Grafana answered %s with %d: %s', $path, $answer['status'], substr($answer['body'], 0, 200)));

    return json($answer['body'], 'Grafana');
}

/**
 * Signs a user in to web through Traefik and authentik; the requests carry the User-Agents $agent/start,
 * $agent/callback and $agent/landing.
 *
 * @return array{browser: Http, session: string, code: string}
 */
function signInToWeb(string $user, string $agent): array
{
    $browser = new Http();
    $app = env('APP_URL');
    $start = $browser->get($app . '/', $agent . '/start');
    $authorize = (string) $start['location'];
    expect($start['status'] === 302 && str_starts_with($authorize, env('AUTHENTIK_URL') . '/application/o/authorize/?'), sprintf('the landing page answered %d to %s', $start['status'], $authorize));
    $provider = new Client(env('AUTHENTIK_URL'));
    signIn($provider, $user, env('DEV_USER_PASSWORD'));
    $callback = (string) $provider->request('GET', $authorize, follow: false)['location'];
    expect(str_starts_with($callback, $app . '/oidc/callback?'), sprintf('authentik answered the authorization request to %s', $callback));
    parse_str((string) parse_url($callback, PHP_URL_QUERY), $query);
    $code = is_string($query['code'] ?? null) ? $query['code'] : '';
    expect($code !== '', 'the callback carries no code');
    $returned = $browser->get($callback, $agent . '/callback');
    expect($returned['status'] === 302, sprintf('the callback answered %d', $returned['status']));
    $landing = $browser->get($app . '/', $agent . '/landing');
    expect($landing['status'] === 200 && str_contains($landing['body'], 'Signed in as'), sprintf('the landing page answered %d', $landing['status']));
    $session = $browser->cookies()[SESSION_COOKIE] ?? null;
    expect(is_string($session), 'the browser holds no session cookie');

    return ['browser' => $browser, 'session' => $session, 'code' => $code];
}

/**
 * The log lines VictoriaLogs holds for a trace, once it has lines of each of the services.
 *
 * @param list<string> $services
 *
 * @return list<array<mixed>>
 */
function logsOf(string $traceId, array $services): array
{
    return eventually(static function () use ($traceId, $services): ?array {
        $answer = new Http()->get(env('LOGS_URL') . '/select/logsql/query?' . http_build_query(['query' => 'trace_id:="' . $traceId . '"']), 'check-obs');
        if ($answer['status'] !== 200) {
            return null;
        }
        $lines = [];
        foreach (explode("\n", trim($answer['body'])) as $line) {
            if ($line !== '') {
                $lines[] = json($line, 'VictoriaLogs');
            }
        }

        return array_diff($services, array_column($lines, 'service.name')) === [] ? $lines : null;
    }, sprintf('VictoriaLogs has no lines of %s with the trace id %s', implode(' and ', $services), $traceId));
}

/**
 * The principal ids that the log lines of web name for the request sent with the User-Agent.
 *
 * @return list<string>
 */
function principalsOfRequest(string $agent): array
{
    $traceId = (string) (traceOf('web', $agent)['trace']['traceID'] ?? '');
    $principals = [];
    foreach (logsOf($traceId, ['web']) as $line) {
        if (($line['service.name'] ?? null) === 'web' && is_string($line['principal_id'] ?? null)) {
            $principals[] = $line['principal_id'];
        }
    }

    return array_values(array_unique($principals));
}

function randomHex(int $bytes): string
{
    return bin2hex(random_bytes($bytes));
}

/**
 * Sends one OTLP/JSON export to the Collector.
 *
 * @param array<string, mixed> $body
 */
function export(string $signal, array $body): void
{
    $answer = new Http()->request('POST', env('COLLECTOR_URL') . '/v1/' . $signal, 'check-obs', ['Content-Type: application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    expect($answer['status'] === 200, sprintf('the Collector answered %d to %s: %s', $answer['status'], $signal, substr($answer['body'], 0, 200)));
}

/**
 * Signs alice in to web and gives the access token that web stored for her.
 */
function accessToken(string $agent): string
{
    // Traefik routes to a recreated container a moment after it is healthy, and the login calls identity through it.
    eventually(static fn(): ?bool => new Http()->get(env('API_URL') . '/identity/health/live', $agent)['status'] === 200 ? true : null, 'Traefik does not route to identity');
    $valkey = new Redis();
    $valkey->connect(env('VALKEY_HOST'));
    $session = signInToWeb(USER, $agent)['session'];
    $token = storedTokens($valkey, $session)[0];
    $valkey->del(SESSION_PREFIX . $session, TOKEN_PREFIX . $session);

    return $token;
}

/**
 * An active tenant that alice is a member of; she signs up when she has none, and the workflow of identity provisions it.
 */
function tenantOfAlice(string $accessToken): string
{
    $http = new Http();
    $find = static function () use ($http, $accessToken): ?string {
        $answer = $http->get(env('IDENTITY_URL') . '/v1/me/tenants', 'check-obs', 'Authorization: Bearer ' . $accessToken);
        expect($answer['status'] === 200, sprintf('GET /v1/me/tenants answered %d: %s', $answer['status'], substr($answer['body'], 0, 200)));
        foreach (json($answer['body'], 'GET /v1/me/tenants')['items'] ?? [] as $tenant) {
            if (is_array($tenant) && ($tenant['status'] ?? null) === 'active' && ($tenant['access'] ?? null) === 'member') {
                return (string) ($tenant['id'] ?? '');
            }
        }

        return null;
    };
    $tenant = $find();
    if ($tenant === null) {
        $answer = $http->request('POST', env('IDENTITY_URL') . '/v1/me/sign-up', 'check-obs', ['Authorization: Bearer ' . $accessToken]);
        expect($answer['status'] === 200, sprintf('POST /v1/me/sign-up answered %d: %s', $answer['status'], substr($answer['body'], 0, 200)));
        $deadline = microtime(true) + 60;
        while (($tenant = $find()) === null && microtime(true) < $deadline) {
            usleep(500_000);
        }
    }
    expect($tenant !== null, 'alice has no active tenant 60 s after her sign-up');

    return $tenant;
}

/**
 * The answer of VictoriaMetrics to an instant query, the samples of the last 30 s included.
 *
 * @return list<array{labels: array<string, string>, value: float}>
 */
function metric(string $query): array
{
    $answer = new Http()->get(env('METRICS_URL') . '/api/v1/query?' . http_build_query(['query' => $query, 'latency_offset' => '1ms', 'nocache' => '1']), 'check-obs');
    expect($answer['status'] === 200, sprintf('VictoriaMetrics answered %d: %s', $answer['status'], substr($answer['body'], 0, 200)));
    $samples = [];
    foreach (json($answer['body'], 'VictoriaMetrics')['data']['result'] ?? [] as $result) {
        $samples[] = ['labels' => $result['metric'], 'value' => (float) $result['value'][1]];
    }

    return $samples;
}

/**
 * The checks of identity so far, by their source, and the calls of OpenFGA whose duration it recorded.
 *
 * @return array{memo: int, openfga: int, durations: int}
 */
function checksOfIdentity(): array
{
    $counts = ['memo' => 0, 'openfga' => 0, 'durations' => 0];
    foreach (metric('sum by (source) (last_over_time({__name__="authz.checks", service.name="identity"}[2h]))') as $sample) {
        $counts[$sample['labels']['source'] ?? ''] = (int) $sample['value'];
    }
    foreach (metric('sum(last_over_time({__name__="authz.check.duration_count", service.name="identity"}[2h]))') as $sample) {
        $counts['durations'] = (int) $sample['value'];
    }

    return $counts;
}

/**
 * Waits until identity counted exactly the checks $expected more than $before, and then that it counts no more.
 *
 * @param array{memo: int, openfga: int, durations: int} $before
 * @param array{memo: int, openfga: int, durations: int} $expected
 */
function expectChecks(array $before, array $expected): void
{
    $added = [];
    $read = static function () use ($before, &$added): array {
        foreach (checksOfIdentity() as $kind => $count) {
            $added[$kind] = $count - $before[$kind];
        }

        return $added;
    };
    try {
        eventually(static fn(): ?bool => $read() === $expected ? true : null, '');
        sleep(2);
        $settled = $read() === $expected;
    } catch (RuntimeException $exception) {
        $settled = false;
        expect($exception->getMessage() === '', $exception->getMessage());
    }
    expect($settled, sprintf('VictoriaMetrics counts %s more checks of identity, expected %s', json_encode($added, JSON_THROW_ON_ERROR), json_encode($expected, JSON_THROW_ON_ERROR)));
}

/**
 * Sends $count GET requests, CONCURRENT_REQUESTS at a time, and gives their bodies; each has to answer 200.
 *
 * @return list<string>
 */
function concurrently(string $url, string $authorization, int $count): array
{
    $multi = curl_multi_init();
    $bodies = [];
    $sent = 0;
    $add = static function () use ($multi, $url, $authorization, &$sent): void {
        $curl = curl_init($url);
        expect($curl !== false, 'curl_init() failed');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'check-obs', CURLOPT_HTTPHEADER => [$authorization]]);
        curl_multi_add_handle($multi, $curl);
        ++$sent;
    };
    while ($sent < min($count, CONCURRENT_REQUESTS)) {
        $add();
    }
    while (count($bodies) < $count) {
        curl_multi_exec($multi, $running);
        while (($done = curl_multi_info_read($multi)) !== false) {
            $status = curl_getinfo($done['handle'], CURLINFO_RESPONSE_CODE);
            $body = (string) curl_multi_getcontent($done['handle']);
            expect($status === 200, sprintf('%s answered %d: %s', $url, $status, substr($body, 0, 200)));
            $bodies[] = $body;
            curl_multi_remove_handle($multi, $done['handle']);
            if ($sent < $count) {
                $add();
            }
        }
        curl_multi_select($multi, 0.1);
    }

    return $bodies;
}

/**
 * Polls until $find returns something other than null.
 *
 * @template T
 *
 * @param callable(): (T|null) $find
 *
 * @return T
 */
function eventually(callable $find, string $failure, float $timeout = ARRIVAL): mixed
{
    $deadline = microtime(true) + $timeout;
    do {
        $found = $find();
        if ($found !== null) {
            return $found;
        }
        usleep(500_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException($failure);
}

/**
 * @param list<float> $values
 */
function percentile(array $values, float $fraction): float
{
    sort($values);

    return $values[(int) floor($fraction * (count($values) - 1))];
}

/**
 * @param array<string, callable(): string> $checks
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

$run = 'check-obs/' . randomHex(4);
$mode = $argv[1] ?? '';

if ($mode === 'traces') {
    $valkey = new Redis();
    $valkey->connect(env('VALKEY_HOST'));
    $session = null;
    /** @var array<string, array<mixed>> $loginTraces */
    $loginTraces = [];
    /** @var array<string, list<array<mixed>>> $loginLogs */
    $loginLogs = [];
    $callbackCode = '';

    $failures = run([
        'data sources' => static function (): string {
            $sources = [];
            foreach (grafana('/api/datasources') as $source) {
                if (is_array($source) && is_string($source['uid'] ?? null)) {
                    $sources[$source['uid']] = $source['type'] ?? null;
                }
            }
            ksort($sources);
            $expected = DATA_SOURCES;
            ksort($expected);
            expect($sources === $expected, sprintf('Grafana has the data sources %s', json_encode($sources, JSON_THROW_ON_ERROR)));
            foreach (array_keys(DATA_SOURCES) as $uid) {
                $health = grafana('/api/datasources/uid/' . $uid . '/health');
                expect(($health['status'] ?? null) === 'OK', sprintf('the data source %s is not healthy: %s', $uid, json_encode($health, JSON_THROW_ON_ERROR)));
            }

            return sprintf('Grafana at %s shows %s to the anonymous viewer, each healthy', env('GRAFANA_URL'), implode(', ', array_keys(DATA_SOURCES)));
        },
        'login' => static function () use ($run, $valkey, &$session, &$callbackCode): string {
            ['session' => $session, 'code' => $callbackCode] = signInToWeb(USER, $run);
            storedTokens($valkey, $session);

            return sprintf('%s signed in to web through Traefik and authentik', USER);
        },
        'one trace' => static function () use ($run, &$loginTraces): string {
            foreach (['callback' => 'the login hook', 'landing' => 'the landing page'] as $step => $what) {
                $trace = wholeTrace(traceOf('web', $run . '/' . $step)['trace']);
                expectWebCallsIdentity($trace, $what);
                $loginTraces[$step] = $trace;
            }
            $hook = spans($loginTraces['callback']);
            $queries = array_filter($hook, static fn(array $span): bool => $span['service'] === 'identity' && isset($span['tags']['db.query.text']));
            expect($queries !== [], 'the login hook has no database span of identity');

            return sprintf('the callback (with the login hook) and the landing page (with GET /v1/me) are each one trace with spans of web and identity; the hook has %d database spans', count($queries));
        },
        'logs of the trace' => static function () use (&$loginTraces, &$loginLogs): string {
            $counts = [];
            foreach ($loginTraces as $step => $trace) {
                $traceId = (string) ($trace['traceID'] ?? '');
                $lines = logsOf($traceId, ['web', 'identity']);
                $principals = array_values(array_unique(array_filter(array_column($lines, 'principal_id'), is_string(...))));
                expect(count($principals) === 1, sprintf('the log lines of the %s name the principals %s', $step, json_encode($principals, JSON_THROW_ON_ERROR)));
                foreach ($lines as $line) {
                    expect(($line['span_id'] ?? '') !== '', sprintf('a log line of the %s has no span id', $step));
                }
                $loginLogs[$step] = $lines;
                $counts[] = sprintf('%d lines of the %s', count($lines), $step);
            }
            expect($counts !== [], 'there is no trace of the login');

            return sprintf('a query of VictoriaLogs by the trace id returns lines of web and identity with one principal: %s', implode(', ', $counts));
        },
        'link to the trace' => static function () use (&$loginTraces): string {
            $source = grafana('/api/datasources/uid/victoria-logs');
            $links = is_array($source['jsonData']['derivedFields'] ?? null) ? $source['jsonData']['derivedFields'] : [];
            $link = ['name' => 'trace_id', 'matcherType' => 'label', 'matcherRegex' => 'trace_id', 'url' => '${__value.raw}', 'urlDisplayLabel' => 'View trace', 'datasourceUid' => 'victoria-traces'];
            expect(in_array($link, $links), sprintf('the log lines of VictoriaLogs do not link to their trace: %s', json_encode($links, JSON_THROW_ON_ERROR)));
            $traceId = (string) ($loginTraces['landing']['traceID'] ?? '');
            $now = (int) (microtime(true) * 1000);
            $answer = grafana('/api/ds/query', [
                'from' => (string) ($now - 3_600_000),
                'to' => (string) $now,
                'queries' => [['refId' => 'A', 'datasource' => ['uid' => 'victoria-logs'], 'expr' => 'trace_id:="' . $traceId . '"', 'queryType' => 'instant', 'maxLines' => 1000]],
            ]);
            $fields = $answer['results']['A']['frames'][0]['schema']['fields'] ?? [];
            $values = $answer['results']['A']['frames'][0]['data']['values'] ?? [];
            $labels = is_array($fields) && is_array($values) ? $values[array_search('labels', array_column($fields, 'name'), true)] ?? [] : [];
            expect(is_array($labels) && $labels !== [], 'Grafana reads no log line of the landing page');
            foreach ($labels as $label) {
                expect(is_array($label) && ($label['trace_id'] ?? null) === $traceId, 'a log line Grafana reads carries no trace_id label for its link');
            }

            return sprintf('the VictoriaLogs data source links the trace_id of a log line to the trace in VictoriaTraces, and Grafana reads the %d lines of the landing page with it', count($labels));
        },
        'grafana reads the trace' => static function () use (&$loginTraces): string {
            $traceId = (string) ($loginTraces['landing']['traceID'] ?? '');
            expect($traceId !== '', 'there is no trace of the landing page');
            $expected = count(spans($loginTraces['landing']));
            $rows = 0;
            try {
                eventually(static function () use ($traceId, $expected, &$rows): ?int {
                    $now = (int) (microtime(true) * 1000);
                    $answer = new Http()->request('POST', env('GRAFANA_URL') . '/api/ds/query', 'check-obs', ['Content-Type: application/json'], json_encode([
                        'from' => (string) ($now - 3_600_000),
                        'to' => (string) $now,
                        'queries' => [['refId' => 'A', 'datasource' => ['uid' => 'victoria-traces'], 'queryType' => '', 'query' => $traceId]],
                    ], JSON_THROW_ON_ERROR));
                    $frames = $answer['status'] === 200 ? (json($answer['body'], 'Grafana')['results']['A']['frames'] ?? []) : [];
                    $rows = is_array($frames) && is_array($frames[0]['data']['values'][0] ?? null) ? count($frames[0]['data']['values'][0]) : 0;

                    return $rows === $expected ? $rows : null;
                }, '');
            } catch (RuntimeException $exception) {
                if ($exception->getMessage() !== '') {
                    throw $exception;
                }
                throw new RuntimeException(sprintf('Grafana reads %d of the %d spans that VictoriaTraces holds of the trace %s by its id', $rows, $expected, $traceId));
            }

            return sprintf('the default data source of Grafana reads the %d spans of the trace %s', $rows, $traceId);
        },
        'no token' => static function () use ($valkey, &$session, &$loginTraces, &$loginLogs, &$callbackCode): string {
            expect(is_string($session) && count($loginTraces) === 2 && count($loginLogs) === 2, 'the login did not complete');
            $dump = json_encode($loginTraces, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $logs = json_encode($loginLogs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            foreach (storedTokens($valkey, $session) as $index => $token) {
                expect(!str_contains($dump, $token), sprintf('token %d of the session is in a span', $index));
                expect(!str_contains($logs, $token), sprintf('token %d of the session is in a log line', $index));
            }
            expect(preg_match('/bearer\s/i', $dump) !== 1, 'a span carries a bearer authorization');
            expect(preg_match('/bearer\s+(?!\[redacted\])/i', $logs) !== 1, 'a log line carries a bearer authorization');
            expect(!str_contains($dump, $callbackCode), 'the code of the callback is in a span');
            expect(!str_contains($logs, $callbackCode), 'the code of the callback is in a log line');
            $callback = array_values(array_filter(servers(spans($loginTraces['callback']), 'web')));
            expect(($callback[0]['tags']['url.full'] ?? null) === env('APP_URL') . '/oidc/callback', sprintf('the callback span records the URL %s', json_encode($callback[0]['tags']['url.full'] ?? null, JSON_THROW_ON_ERROR)));

            return 'neither the access, ID or refresh token of the session, nor a bearer authorization, nor the code of the callback is in a span or a log line; url.full of the callback has no query';
        },
        'exports not recorded' => static function (): string {
            foreach (['web', 'identity'] as $service) {
                $found = traces(['service' => $service, 'tags' => json_encode(['peer.service' => 'otel-collector'], JSON_THROW_ON_ERROR), 'limit' => '1']);
                expect($found === [], sprintf('a call of %s to the Collector is a span', $service));
            }

            return 'the OTLP exports of web and identity to the Collector are no spans of their own';
        },
        'new trace at the edge' => static function () use ($run): string {
            $traceId = randomHex(16);
            $answer = new Http()->get(env('APP_URL') . '/login/failed', $run . '/edge', sprintf('traceparent: 00-%s-%s-01', $traceId, randomHex(8)), 'tracestate: vendor=value');
            expect($answer['status'] === 200, sprintf('/login/failed answered %d', $answer['status']));
            $trace = traceOf('web', $run . '/edge')['trace'];
            expect(($trace['traceID'] ?? null) !== $traceId, 'web continued the trace context sent from outside');
            $server = servers(spans($trace), 'web')[0] ?? null;
            expect($server !== null && $server['parent'] === null, 'the request to web is not the root of its trace');

            return 'Traefik removes traceparent and tracestate on the way to web: a request from outside starts a new trace';
        },
        'logs and metrics' => static function () use ($run): string {
            $traceId = randomHex(16);
            $nanos = (string) (int) (microtime(true) * 1e9);
            $resource = ['attributes' => [['key' => 'service.name', 'value' => ['stringValue' => 'check-obs']]]];
            export('logs', ['resourceLogs' => [['resource' => $resource, 'scopeLogs' => [['logRecords' => [[
                'timeUnixNano' => $nanos, 'severityText' => 'INFO', 'body' => ['stringValue' => $run], 'traceId' => $traceId, 'spanId' => randomHex(8),
            ]]]]]]]);
            export('metrics', ['resourceMetrics' => [['resource' => $resource, 'scopeMetrics' => [['metrics' => [[
                'name' => 'gm_check_obs', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nanos, 'asInt' => '1', 'attributes' => [['key' => 'run', 'value' => ['stringValue' => $run]]]]]],
            ]]]]]]]);
            eventually(static function () use ($traceId): ?bool {
                $answer = new Http()->get(env('LOGS_URL') . '/select/logsql/query?' . http_build_query(['query' => 'trace_id:="' . $traceId . '"']), 'check-obs');

                return $answer['status'] === 200 && trim($answer['body']) !== '' ? true : null;
            }, 'VictoriaLogs has no log line with the trace id sent to the Collector');
            eventually(static function () use ($run): ?bool {
                // The series API, because a query leaves out the last 30 s (-search.latencyOffset).
                $answer = new Http()->get(env('METRICS_URL') . '/api/v1/series?' . http_build_query(['match[]' => sprintf('gm_check_obs{run="%s"}', $run)]), 'check-obs');
                $result = $answer['status'] === 200 ? (json($answer['body'], 'VictoriaMetrics')['data'] ?? []) : [];

                return is_array($result) && $result !== [] ? true : null;
            }, 'VictoriaMetrics has no sample of the metric sent to the Collector');

            return 'an OTLP log record and an OTLP metric sent to the Collector reach VictoriaLogs and VictoriaMetrics';
        },
    ]);

    if (is_string($session)) {
        $valkey->del(SESSION_PREFIX . $session, TOKEN_PREFIX . $session);
    }
} elseif ($mode === 'stdout') {
    $service = $argv[2] ?? '';
    $failures = run([
        'standard output of ' . $service => static function () use ($service): string {
            $lines = 0;
            $traced = 0;
            $principals = [];
            while (($line = fgets(STDIN)) !== false) {
                ++$lines;
                $record = json_decode($line, true);
                expect(is_array($record) && !array_is_list($record), sprintf('line %d is not a JSON object: %s', $lines, substr($line, 0, 200)));
                expect(array_keys($record) === LINE_FIELDS, sprintf('line %d has the fields %s', $lines, implode(', ', array_keys($record))));
                if (is_string($record['trace_id'])) {
                    expect(is_string($record['span_id']), sprintf('line %d names a trace without a span', $lines));
                    ++$traced;
                }
                if (is_string($record['principal_id'])) {
                    $principals[$record['principal_id']] = true;
                }
            }
            expect($traced > 0, sprintf('%s wrote no line of a traced request', $service));
            expect(count($principals) === 1, sprintf('the lines of %s name %d principals', $service, count($principals)));

            return sprintf('every one of the %d lines %s wrote is a JSON object with the trace, span, tenant and principal fields; %d belong to a trace, and they name one principal', $lines, $service, $traced);
        },
    ]);
} elseif ($mode === 'worker') {
    $unsampled = randomHex(16);
    $valkey = new Redis();
    $valkey->connect(env('VALKEY_HOST'));
    $failures = run([
        'one user after another' => static function () use ($run, $valkey): string {
            // Traefik routes to the recreated container of web a moment after it is healthy.
            eventually(static fn(): ?bool => new Http()->get(env('APP_URL') . '/login/failed', 'check-obs')['status'] === 200 ? true : null, 'Traefik does not route to web');
            $alice = signInToWeb(USER, $run . '/alice');
            $bob = signInToWeb(OTHER_USER, $run . '/bob');
            $principals = [];
            try {
                foreach (range(1, 2) as $round) {
                    foreach (['alice' => $alice, 'bob' => $bob] as $user => $signedIn) {
                        $agent = sprintf('%s/%s/%d', $run, $user, $round);
                        $answer = $signedIn['browser']->get(env('APP_URL') . '/', $agent);
                        expect($answer['status'] === 200, sprintf('the landing page of %s answered %d', $user, $answer['status']));
                        $principals[$user][] = principalsOfRequest($agent);
                    }
                }
            } finally {
                foreach ([$alice, $bob] as $signedIn) {
                    $valkey->del(SESSION_PREFIX . $signedIn['session'], TOKEN_PREFIX . $signedIn['session']);
                }
            }
            foreach ($principals as $user => $requests) {
                expect(count(array_unique(array_merge(...$requests))) === 1 && count($requests[0]) === 1, sprintf('the log lines of the requests of %s name the principals %s', $user, json_encode($requests, JSON_THROW_ON_ERROR)));
            }
            expect($principals['alice'][0] !== $principals['bob'][0], 'the requests of alice and bob name the same principal');

            return sprintf('on the one worker thread, the requests of %s and %s, one after the other, each log only the principal of their own user', USER, OTHER_USER);
        },
        'consecutive requests' => static function () use ($run, $unsampled): string {
            $web = env('WEB_URL') . '/login/failed';
            $answer = new Http()->get($web, $run . '/unsampled', sprintf('traceparent: 00-%s-%s-00', $unsampled, randomHex(8)));
            expect($answer['status'] === 200, sprintf('the unsampled request answered %d', $answer['status']));
            $traceIds = [];
            $arrivals = [];
            foreach (range(1, 3) as $number) {
                $agent = sprintf('%s/%d', $run, $number);
                $answer = new Http()->get($web, $agent);
                expect($answer['status'] === 200, sprintf('request %d answered %d', $number, $answer['status']));
                ['trace' => $trace, 'seconds' => $arrivals[]] = traceOf('web', $agent);
                $spans = spans($trace);
                $servers = servers($spans);
                expect(count($servers) === 1 && ($servers[0]['tags']['user_agent.original'] ?? null) === $agent, sprintf('the trace of request %d holds the server spans of other requests', $number));
                expect($servers[0]['parent'] === null, sprintf('request %d continued the context of an earlier request', $number));
                $traceIds[] = (string) ($trace['traceID'] ?? '');
            }
            expect(count(array_unique($traceIds)) === 3 && !in_array($unsampled, $traceIds, true), 'two requests share a trace');

            return sprintf('after an unsampled request, three requests on the one worker thread are each a trace of its own, the root of it, found %.1f s at most after its response and before the next request', max($arrivals));
        },
        'unsampled' => static function () use ($unsampled): string {
            $answer = new Http()->get(env('TRACES_URL') . '/select/jaeger/api/traces/' . $unsampled, 'check-obs');
            $data = $answer['status'] === 200 ? (json($answer['body'], 'the Jaeger API')['data'] ?? []) : [];
            expect($data === [] || $data === null, 'the unsampled request was exported');

            return 'the unsampled request left no span';
        },
    ]);
} elseif ($mode === 'measure') {
    $label = $argv[2] ?? 'web';
    $http = new Http();
    $web = env('WEB_URL') . '/login/failed';
    foreach (range(1, 20) as $number) {
        $http->get($web, $run . '/warm-up');
    }
    $times = [];
    foreach (range(1, MEASURED_REQUESTS) as $number) {
        $answer = $http->get($web, $run . '/measure');
        expect($answer['status'] === 200, sprintf('request %d answered %d', $number, $answer['status']));
        $times[] = $answer['seconds'] * 1000;
    }
    printf("measure %s: median %.2f ms, p95 %.2f ms over %d sequential requests to /login/failed\n", $label, percentile($times, 0.5), percentile($times, 0.95), MEASURED_REQUESTS);
    $failures = 0;
} elseif ($mode === 'metrics') {
    $token = accessToken($run);
    $tenant = tenantOfAlice($token);
    $authorization = 'Authorization: Bearer ' . $token;
    // The checks of the requests before, such as those of the login, arrive before the first count.
    sleep(3);
    $failures = run([
        'metrics of a request' => static function () use ($tenant, $authorization): string {
            $before = checksOfIdentity();
            $answer = new Http()->get(env('IDENTITY_URL') . '/v1/tenants/' . $tenant . '/me/permissions', 'check-obs', $authorization);
            expect($answer['status'] === 200, sprintf('GET /v1/tenants/%s/me/permissions answered %d: %s', $tenant, $answer['status'], substr($answer['body'], 0, 200)));
            $held = count((array) (json($answer['body'], 'identity')['permissions'] ?? []));
            expect($held > 1, sprintf('alice holds %d permissions of her tenant', $held));
            // The gate asks can_view_tenant, which the memo then answers, and one BatchCheck the other permissions.
            expectChecks($before, ['memo' => 1, 'openfga' => $held, 'durations' => $held]);

            return sprintf('GET /v1/tenants/{tenantId}/me/permissions of identity adds its %d checks of OpenFGA and the one of its memo to authz.checks and %d durations to authz.check.duration in VictoriaMetrics', $held, $held);
        },
        'worker threads' => static function () use ($tenant, $authorization): string {
            $before = checksOfIdentity();
            $url = env('IDENTITY_URL') . '/v1/tenants/' . $tenant . '/isolation-probe?other=' . $tenant;
            $threads = [];
            foreach (concurrently($url, $authorization, COUNTED_REQUESTS) as $body) {
                $thread = (string) (json($body, 'the isolation probe')['worker'] ?? '');
                $threads[$thread] = ($threads[$thread] ?? 0) + 1;
            }
            expect(count($threads) > 1, 'one worker thread of identity served every request');
            expectChecks($before, ['memo' => 0, 'openfga' => COUNTED_REQUESTS, 'durations' => COUNTED_REQUESTS]);
            $series = metric('count by (host.name) (last_over_time({__name__="authz.checks", service.name="identity", source="openfga", outcome="allowed", consistency="minimize_latency"}[1m]))');
            expect($series !== [] && max(array_column($series, 'value')) === 1.0, sprintf('the threads of identity write to several series: %s', json_encode($series, JSON_THROW_ON_ERROR)));

            return sprintf('%d requests to identity, %d at a time, on %d worker threads add exactly their %d checks to one series of authz.checks', COUNTED_REQUESTS, CONCURRENT_REQUESTS, count($threads), COUNTED_REQUESTS);
        },
    ]);
} elseif ($mode === 'token') {
    echo accessToken($run), "\n";
    exit(0);
} elseif ($mode === 'measure-identity') {
    $label = $argv[2] ?? 'identity';
    $untraced = $argv[3] ?? null;
    $token = trim((string) stream_get_contents(STDIN));
    expect($token !== '', 'no access token on standard input');
    $url = env('IDENTITY_URL') . '/v1/tenants/' . tenantOfAlice($token) . '/me/permissions';
    $http = new Http();
    $times = [];
    foreach (range(1, 20 + MEASURED_REQUESTS) as $number) {
        $answer = $http->get($url, $run . '/measure', 'Authorization: Bearer ' . $token);
        expect($answer['status'] === 200, sprintf('request %d answered %d', $number, $answer['status']));
        if ($number > 20) {
            $times[] = $answer['seconds'] * 1000;
        }
    }
    $p95 = percentile($times, 0.95);
    printf("measure identity %s: median %.2f ms, p95 %.2f ms over %d sequential requests to /v1/tenants/{tenantId}/me/permissions\n", $label, percentile($times, 0.5), $p95, MEASURED_REQUESTS);
    $failures = $untraced === null ? 0 : run([
        'request that exports metrics' => static function () use ($untraced, $p95): string {
            expect(is_numeric($untraced), sprintf('no p95 without the SDK to compare the %.2f ms with', $p95));
            expect($p95 <= (float) $untraced + SDK_MARGIN, sprintf('a request took %.2f ms at p95, more than %d ms above the %.2f ms without the SDK', $p95, SDK_MARGIN, (float) $untraced));

            return sprintf('a request of identity that checks permissions takes %.2f ms at p95 with its spans, logs and metrics exported, against %.2f ms without the SDK', $p95, (float) $untraced);
        },
    ]);
} elseif ($mode === 'rules') {
    $failures = run([
        'recording rules' => static function (): string {
            $values = [];
            foreach (['service:authz_checks_memo:ratio5m', 'service:authz_checks_denied:rate5m'] as $rule) {
                $values[] = eventually(static function () use ($rule): ?string {
                    $samples = metric('last_over_time({__name__="' . $rule . '", service.name="identity"}[15m])');

                    return $samples === [] ? null : sprintf('%s %.3f', $rule, $samples[0]['value']);
                }, sprintf('vmalert wrote no %s of identity to VictoriaMetrics', $rule), RULE_ARRIVAL);
            }

            return 'vmalert writes the rules of docker/vmalert/rules/authz.yaml for identity: ' . implode(', ', $values);
        },
    ]);
} elseif ($mode === 'without-obs') {
    $untraced = $argv[2] ?? '';
    $failures = run([
        'request without obs' => static function () use ($run, $untraced): string {
            $http = new Http();
            $web = env('WEB_URL') . '/login/failed';
            $start = hrtime(true);
            foreach (range(1, WITHOUT_OBS_REQUESTS) as $number) {
                $answer = $http->get($web, $run . '/load');
                expect($answer['status'] === 200, sprintf('request %d answered %d', $number, $answer['status']));
            }
            $loaded = (hrtime(true) - $start) / 1e9;
            $times = [];
            foreach (range(1, MEASURED_REQUESTS) as $number) {
                $answer = $http->get($web, $run . '/measure');
                expect($answer['status'] === 200, sprintf('request %d answered %d', $number, $answer['status']));
                $times[] = $answer['seconds'] * 1000;
            }
            $p95 = percentile($times, 0.95);
            expect(is_numeric($untraced), sprintf('no p95 without the SDK to compare the %.2f ms after %d requests with', $p95, WITHOUT_OBS_REQUESTS));
            expect($p95 <= (float) $untraced + SDK_MARGIN, sprintf('after %d requests a request took %.2f ms at p95, more than %d ms above the %.2f ms without the SDK', WITHOUT_OBS_REQUESTS, $p95, SDK_MARGIN, (float) $untraced));

            return sprintf('after %d requests in %.1f s, %d sequential requests to /login/failed took %.2f ms at the median and %.2f ms at p95, against %.2f ms at p95 without the SDK', WITHOUT_OBS_REQUESTS, $loaded, MEASURED_REQUESTS, percentile($times, 0.5), $p95, (float) $untraced);
        },
    ]);
} else {
    fwrite(STDERR, "usage: php check-obs.php traces|stdout <service>|metrics|worker|measure <label>|token|measure-identity <label> [<p95 without the SDK>]|rules|without-obs <p95 without the SDK>\n");
    exit(2);
}

if ($failures > 0) {
    printf("== %d check(s) failed\n", $failures);
    exit(1);
}
echo "== all checks passed\n";
