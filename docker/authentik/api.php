<?php

declare(strict_types=1);

// The authentik API for the scripts of this directory and the checks under tests/ that sign in at authentik.

const BLUEPRINTS = ['custom/services.yaml', 'custom/users.yaml', 'custom/web.yaml'];

function env(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException(sprintf('%s is not set', $name));
    }

    return $value;
}

/**
 * An HTTP client with its own cookies. get(), post() and form() require a 2xx answer in JSON.
 */
final class Client
{
    private readonly CurlHandle $curl;

    /**
     * @param list<string> $headers sent with every request
     */
    public function __construct(
        private readonly string $base,
        private readonly ?string $token = null,
        private readonly array $headers = [],
    ) {
        $curl = curl_init();
        if ($curl === false) {
            throw new RuntimeException('curl_init() failed');
        }
        $this->curl = $curl;
        curl_setopt_array($this->curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_COOKIEFILE => '',
        ]);
    }

    /**
     * @return array<mixed>
     */
    public function get(string $path): array
    {
        return $this->json($this->request('GET', $path));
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
        return $this->json($this->request('POST', $path, json_encode($body, JSON_THROW_ON_ERROR), ['Content-Type: application/json']));
    }

    /**
     * @param array<string, string> $fields
     * @param list<string>          $headers
     *
     * @return array<mixed>
     */
    public function form(string $path, array $fields, array $headers = []): array
    {
        return $this->json($this->request('POST', $path, http_build_query($fields), [...$headers, 'Content-Type: application/x-www-form-urlencoded']));
    }

    public function delete(string $path): void
    {
        $response = $this->request('DELETE', $path);
        if ($response['status'] !== 204) {
            throw new RuntimeException(sprintf('DELETE %s answered %d: %s', $response['url'], $response['status'], substr($response['body'], 0, 200)));
        }
    }

    /**
     * Any answer; redirects are followed unless $follow is false, and then the location is returned.
     *
     * @param list<string> $headers
     *
     * @return array{url: string, status: int, location: string|null, body: string}
     */
    public function request(string $method, string $path, ?string $body = null, array $headers = [], bool $follow = true): array
    {
        $url = str_starts_with($path, 'https://') ? $path : $this->base . $path;
        if ($url === '') {
            throw new RuntimeException('no URL to request');
        }
        $headers = [...$this->headers, ...$headers, 'Accept: application/json'];
        if ($this->token !== null) {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }
        $location = null;
        curl_setopt_array($this->curl, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_CUSTOMREQUEST => $method === 'DELETE' ? 'DELETE' : null,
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
        $answer = curl_exec($this->curl);
        if (!is_string($answer)) {
            throw new RuntimeException(sprintf('%s %s failed: %s', $method, $url, curl_error($this->curl)));
        }

        return ['url' => $url, 'status' => curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), 'location' => $location, 'body' => $answer];
    }

    /**
     * @param array{url: string, status: int, location: string|null, body: string} $response
     *
     * @return array<mixed>
     */
    private function json(array $response): array
    {
        ['url' => $url, 'status' => $status, 'body' => $body] = $response;
        if ($status < 200 || $status > 299) {
            throw new RuntimeException(sprintf('%s answered %d: %s', $url, $status, substr($body, 0, 200)));
        }
        $answer = json_decode($body, true);
        if (!is_array($answer)) {
            throw new RuntimeException(sprintf('%s did not answer with JSON: %s', $url, substr($body, 0, 200)));
        }

        return $answer;
    }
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
    expect(field($stage, 'component') === 'ak-stage-identification', sprintf('the flow starts with %s', json_encode(field($stage, 'component'), JSON_THROW_ON_ERROR)));
    $stage = $browser->post($flow, ['component' => 'ak-stage-identification', 'uid_field' => $username]);
    expect(field($stage, 'component') === 'ak-stage-password', sprintf('after the username of %s the flow asks for %s', $username, json_encode(field($stage, 'component'), JSON_THROW_ON_ERROR)));

    return $browser->post($flow, ['component' => 'ak-stage-password', 'password' => $password]);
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
    $result = $results[0] ?? null;
    if (count($results) !== 1 || !is_array($result)) {
        throw new RuntimeException(sprintf('%d objects at %s, expected one', count($results), $path));
    }

    return $result;
}

/**
 * @return array<mixed>
 */
function lookup(Client $api, string $path): array
{
    return nested($api->get($path), 'results');
}

/**
 * @phpstan-assert true $condition
 */
function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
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

/**
 * The enabled blueprint instances by path.
 *
 * @return array<string, array<mixed>>
 */
function instances(Client $api): array
{
    $instances = [];
    foreach (lookup($api, '/api/v3/managed/blueprints/?page_size=500') as $instance) {
        if (is_array($instance) && field($instance, 'enabled') === true) {
            $instances[text($instance, 'path')] = $instance;
        }
    }

    return $instances;
}

/**
 * The instances that are not successful and the blueprints of BLUEPRINTS without an instance, as text.
 *
 * @param array<string, array<mixed>> $instances
 */
function unsuccessful(array $instances): string
{
    $found = [];
    foreach ($instances as $path => $instance) {
        if (field($instance, 'status') !== 'successful') {
            $found[] = sprintf('%s (%s)', $path, text($instance, 'status'));
        }
    }
    foreach (BLUEPRINTS as $path) {
        if (!isset($instances[$path])) {
            $found[] = sprintf('%s (no instance)', $path);
        }
    }

    return implode(', ', $found);
}
