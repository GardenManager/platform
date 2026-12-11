<?php

declare(strict_types=1);

// Run by the authentik-init container at every start, with AUTHENTIK_URL and AUTHENTIK_TOKEN set: waits until the
// worker has no blueprint task left, applies again every blueprint that failed and BLUEPRINTS, one at a time, and
// requests the discovery document of web.

require __DIR__ . '/api.php';

const TIMEOUT = 300;
const BLUEPRINT_ACTORS = ['authentik.blueprints.v1.tasks.blueprints_discovery', 'authentik.blueprints.v1.tasks.apply_blueprint'];
const UNFINISHED = ['waiting_for_dependencies', 'queued', 'consumed', 'preprocess', 'running', 'postprocess'];

/**
 * The blueprint tasks the worker has yet to finish.
 *
 * @return list<string>
 */
function unfinished(Client $api): array
{
    $states = implode('', array_map(static fn(string $state): string => '&aggregated_status=' . $state, UNFINISHED));
    $unfinished = [];
    foreach (BLUEPRINT_ACTORS as $actor) {
        foreach (lookup($api, sprintf('/api/v3/tasks/tasks/?actor_name=%s%s&page_size=500', $actor, $states)) as $task) {
            if (is_array($task)) {
                $unfinished[] = sprintf('%s (%s)', text($task, 'uid'), text($task, 'state'));
            }
        }
    }

    return $unfinished;
}

/**
 * Waits until the worker has no blueprint task left and has discovered BLUEPRINTS, and returns the instances.
 *
 * @return array<string, array<mixed>>
 */
function settled(Client $api, int $deadline): array
{
    while (true) {
        try {
            $waiting = unfinished($api);
            $instances = instances($api);
            foreach (BLUEPRINTS as $path) {
                if (!isset($instances[$path])) {
                    $waiting[] = sprintf('%s (no instance)', $path);
                }
            }
        } catch (RuntimeException $exception) {
            $instances = [];
            $waiting = [$exception->getMessage()];
        }
        if ($waiting === []) {
            return $instances;
        }
        if (time() >= $deadline) {
            throw new RuntimeException(sprintf('the worker is not done with the blueprints after %d s: %s', TIMEOUT, implode(', ', $waiting)));
        }
        sleep(2);
    }
}

$base = rtrim(env('AUTHENTIK_URL'), '/');
$api = new Client($base, env('AUTHENTIK_TOKEN'));
$deadline = time() + TIMEOUT;
try {
    $instances = settled($api, $deadline);
    $failed = array_keys(array_filter($instances, static fn(array $instance): bool => field($instance, 'status') !== 'successful'));
    $again = [...array_values(array_diff($failed, BLUEPRINTS)), ...BLUEPRINTS];
    foreach ($again as $path) {
        $instance = $instances[$path] ?? throw new RuntimeException(sprintf('%s has no instance', $path));
        $problems = apply($api, text($instance, 'pk'));
        expect($problems === [], sprintf('applying %s reported %s', $path, implode('; ', $problems)));
    }
    $instances = settled($api, $deadline);
    $unsuccessful = unsuccessful($instances);
    expect($unsuccessful === '', sprintf('not successful: %s', $unsuccessful));
    $issuer = text(new Client($base)->get('/application/o/web/.well-known/openid-configuration'), 'issuer');
    expect($issuer === $base . '/', sprintf('the issuer of web is %s, expected %s/', $issuer, $base));
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("authentik-init: %s\n", $exception->getMessage()));
    exit(1);
}
printf("authentik-init: %d blueprint instances are successful; applied again: %s\n", count($instances), implode(', ', $again));
