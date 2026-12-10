<?php

declare(strict_types=1);

// Run by the authentik-init container at every start, with AUTHENTIK_URL and AUTHENTIK_TOKEN set: waits until the
// worker has applied every enabled blueprint, applies BLUEPRINTS again and requests the discovery document of web.

require __DIR__ . '/api.php';

const TIMEOUT = 300;

/**
 * What the worker has yet to apply. A blueprint of BLUEPRINTS that failed counts as applied: applying it again
 * below reports why it fails.
 *
 * @param array<string, array<mixed>> $instances
 *
 * @return list<string>
 */
function pending(array $instances): array
{
    $pending = [];
    foreach ($instances as $path => $instance) {
        $status = text($instance, 'status');
        if ($status !== 'successful' && !($status === 'error' && in_array($path, BLUEPRINTS, true))) {
            $pending[] = sprintf('%s (%s)', $path, $status);
        }
    }
    foreach (BLUEPRINTS as $path) {
        if (!isset($instances[$path])) {
            $pending[] = sprintf('%s (no instance)', $path);
        }
    }

    return $pending;
}

/**
 * @return array<string, array<mixed>>
 */
function settled(Client $api): array
{
    $deadline = time() + TIMEOUT;
    while (true) {
        try {
            $instances = instances($api);
            $pending = pending($instances);
        } catch (RuntimeException $exception) {
            $instances = [];
            $pending = [$exception->getMessage()];
        }
        if ($pending === []) {
            return $instances;
        }
        if (time() >= $deadline) {
            throw new RuntimeException(sprintf('not applied after %d s: %s', TIMEOUT, implode(', ', $pending)));
        }
        sleep(2);
    }
}

$base = rtrim(env('AUTHENTIK_URL'), '/');
$api = new Client($base, env('AUTHENTIK_TOKEN'));
try {
    $instances = settled($api);
    foreach (BLUEPRINTS as $path) {
        $problems = apply($api, text($instances[$path], 'pk'));
        expect($problems === [], sprintf('applying %s reported %s', $path, implode('; ', $problems)));
    }
    $failed = unsuccessful(instances($api));
    expect($failed === '', sprintf('not successful: %s', $failed));
    $issuer = text(new Client($base)->get('/application/o/web/.well-known/openid-configuration'), 'issuer');
    expect($issuer === $base . '/', sprintf('the issuer of web is %s, expected %s/', $issuer, $base));
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("authentik-init: %s\n", $exception->getMessage()));
    exit(1);
}
printf("authentik-init: %d blueprint instances are successful; %s applied again\n", count($instances), implode(' and ', BLUEPRINTS));
