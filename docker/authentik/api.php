<?php

declare(strict_types=1);

// The authentik API for init.php and check-authentik.php.

const BLUEPRINTS = ['custom/users.yaml', 'custom/web.yaml'];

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
