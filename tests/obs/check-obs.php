<?php

declare(strict_types=1);

// Checks the telemetry pipeline from a container of the dev base image, against the running stack:
//   php check-obs.php traces            the data sources of Grafana, one trace across web and identity for a login of
//                                       alice, no token in it, a new trace for a request from outside, and the logs
//                                       and metrics paths of the Collector
//   php check-obs.php worker            consecutive requests to web while it runs one worker thread
//   php check-obs.php measure <label>   the time a request to web takes on that thread
// with APP_URL, WEB_URL, GRAFANA_URL, TRACES_URL, LOGS_URL, METRICS_URL, COLLECTOR_URL, AUTHENTIK_URL,
// DEV_USER_PASSWORD, VALKEY_HOST and WEB_TOKEN_KEY set. tests/obs/check-obs.sh runs it for `make test-obs`.

require '/docker/authentik/api.php';

const USER = 'alice';
const SESSION_COOKIE = '__Host-gm_session';
const SESSION_PREFIX = 'web:session:';
const TOKEN_PREFIX = 'web:tokens:';
const DATA_SOURCES = ['victoria-traces' => 'jaeger', 'victoria-traces-traceql' => 'tempo', 'victoria-logs' => 'victoriametrics-logs-datasource', 'victoria-metrics' => 'prometheus'];
/** Seconds a span may take from the end of its request until VictoriaTraces finds it. */
const ARRIVAL = 15.0;
const MEASURED_REQUESTS = 200;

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
 * Polls until $find returns something other than null.
 *
 * @template T
 *
 * @param callable(): (T|null) $find
 *
 * @return T
 */
function eventually(callable $find, string $failure): mixed
{
    $deadline = microtime(true) + ARRIVAL;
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
    $browser = new Http();
    $session = null;
    /** @var array<string, array<mixed>> $loginTraces */
    $loginTraces = [];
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
        'login' => static function () use ($browser, $run, $valkey, &$session, &$callbackCode): string {
            $app = env('APP_URL');
            $start = $browser->get($app . '/', $run . '/start');
            $authorize = (string) $start['location'];
            expect($start['status'] === 302 && str_starts_with($authorize, env('AUTHENTIK_URL') . '/application/o/authorize/?'), sprintf('the landing page answered %d to %s', $start['status'], $authorize));
            $provider = new Client(env('AUTHENTIK_URL'));
            signIn($provider, USER, env('DEV_USER_PASSWORD'));
            $callback = (string) $provider->request('GET', $authorize, follow: false)['location'];
            expect(str_starts_with($callback, $app . '/oidc/callback?'), sprintf('authentik answered the authorization request to %s', $callback));
            parse_str((string) parse_url($callback, PHP_URL_QUERY), $query);
            $callbackCode = is_string($query['code'] ?? null) ? $query['code'] : '';
            expect($callbackCode !== '', 'the callback carries no code');
            $returned = $browser->get($callback, $run . '/callback');
            expect($returned['status'] === 302, sprintf('the callback answered %d', $returned['status']));
            $landing = $browser->get($app . '/', $run . '/landing');
            expect($landing['status'] === 200 && str_contains($landing['body'], 'Signed in as'), sprintf('the landing page answered %d', $landing['status']));
            $session = $browser->cookies()[SESSION_COOKIE] ?? null;
            expect(is_string($session), 'the browser holds no session cookie');
            storedTokens($valkey, $session);

            return sprintf('%s signed in to web through Traefik and authentik', USER);
        },
        'one trace' => static function () use ($run, &$loginTraces): string {
            foreach (['callback' => 'the login hook', 'landing' => 'the landing page'] as $step => $what) {
                $found = traceOf('web', $run . '/' . $step);
                expectWebCallsIdentity($found['trace'], $what);
                $loginTraces[$step] = $found['trace'];
            }
            $hook = spans($loginTraces['callback']);
            $queries = array_filter($hook, static fn(array $span): bool => $span['service'] === 'identity' && isset($span['tags']['db.query.text']));
            expect($queries !== [], 'the login hook has no database span of identity');

            return sprintf('the callback (with the login hook) and the landing page (with GET /v1/me) are each one trace with spans of web and identity; the hook has %d database spans', count($queries));
        },
        'grafana reads the trace' => static function () use (&$loginTraces): string {
            $traceId = (string) ($loginTraces['landing']['traceID'] ?? '');
            expect($traceId !== '', 'there is no trace of the landing page');
            $expected = count(spans($loginTraces['landing']));
            // VictoriaTraces finds a trace by its id a few seconds after a search finds it.
            $rows = eventually(static function () use ($traceId, $expected): ?int {
                $now = (int) (microtime(true) * 1000);
                $answer = new Http()->request('POST', env('GRAFANA_URL') . '/api/ds/query', 'check-obs', ['Content-Type: application/json'], json_encode([
                    'from' => (string) ($now - 3_600_000),
                    'to' => (string) $now,
                    'queries' => [['refId' => 'A', 'datasource' => ['uid' => 'victoria-traces'], 'queryType' => '', 'query' => $traceId]],
                ], JSON_THROW_ON_ERROR));
                $frames = $answer['status'] === 200 ? (json($answer['body'], 'Grafana')['results']['A']['frames'] ?? []) : [];
                $rows = is_array($frames) && is_array($frames[0]['data']['values'][0] ?? null) ? count($frames[0]['data']['values'][0]) : 0;

                return $rows === $expected ? $rows : null;
            }, sprintf('Grafana does not read the %d spans of the trace %s', $expected, $traceId));

            return sprintf('the default data source of Grafana reads the %d spans of the trace %s', $rows, $traceId);
        },
        'no token' => static function () use ($valkey, &$session, &$loginTraces, &$callbackCode): string {
            expect(is_string($session) && count($loginTraces) === 2, 'the login did not complete');
            $dump = json_encode($loginTraces, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            foreach (storedTokens($valkey, $session) as $index => $token) {
                expect(!str_contains($dump, $token), sprintf('token %d of the session is in a span', $index));
            }
            expect(preg_match('/bearer\s/i', $dump) !== 1, 'a span carries a bearer authorization');
            expect(!str_contains($dump, $callbackCode), 'the code of the callback is in a span');
            $callback = array_values(array_filter(servers(spans($loginTraces['callback']), 'web')));
            expect(($callback[0]['tags']['url.full'] ?? null) === env('APP_URL') . '/oidc/callback', sprintf('the callback span records the URL %s', json_encode($callback[0]['tags']['url.full'] ?? null, JSON_THROW_ON_ERROR)));

            return 'neither the access, ID or refresh token of the session, nor a bearer authorization, nor the code of the callback is in a span; url.full of the callback has no query';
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
} elseif ($mode === 'worker') {
    $unsampled = randomHex(16);
    $failures = run([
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
} else {
    fwrite(STDERR, "usage: php check-obs.php traces|worker|measure <label>\n");
    exit(2);
}

if ($failures > 0) {
    printf("== %d check(s) failed\n", $failures);
    exit(1);
}
echo "== all checks passed\n";
