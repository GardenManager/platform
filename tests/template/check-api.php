<?php

declare(strict_types=1);

// Checks through Traefik that a generated service authenticates the requests of its example API:
//   php check-api.php <service>
// signs alice in at authentik, takes a tenant that she manages, for which she signs up at identity when she has none,
// and creates and reads an example in it. tests/template/check-new-service.sh runs it.

require '/docker/authentik/api.php';
require '/tests/login/web.php';
require '/tests/conformance/providers.php';

const FOREIGN_TENANT = '01JF8ZQ7W5W9W1G3Q9V6Y2T3K4';
const EXAMPLE = ['name' => 'Rose bed'];

function aliceToken(): string
{
    $base = env('AUTHENTIK_URL');

    return text(codeFlow(
        $base . '/application/o/authorize/',
        $base . '/application/o/token/',
        env('OIDC_CLIENT_ID'),
        env('WEB_OIDC_CLIENT_SECRET'),
        static function (string $authorizationRequest) use ($base): string {
            $browser = new Client($base);
            signIn($browser, USER, env('DEV_USER_PASSWORD'));

            return $browser->request('GET', $authorizationRequest, follow: false)['location'] ?? 'no redirect';
        },
    ), 'access_token');
}

/**
 * The first active tenant whose permissions of alice hold can_manage_tenant, which creating an example requires.
 */
function managedTenant(string $accessToken): ?string
{
    $tenants = identity('GET', '/v1/me/tenants', $accessToken);
    expect($tenants['status'] === 200, sprintf('GET /v1/me/tenants of identity answered %d: %s', $tenants['status'], json_encode($tenants['body'])));
    foreach (nested($tenants['body'], 'items') as $tenant) {
        if (!is_array($tenant) || field($tenant, 'status') !== 'active') {
            continue;
        }
        $id = text($tenant, 'id');
        $permissions = identity('GET', sprintf('/v1/tenants/%s/me/permissions', $id), $accessToken);
        if (in_array('can_manage_tenant', nested($permissions['body'], 'permissions'), true)) {
            return $id;
        }
    }

    return null;
}

function signUp(string $accessToken): string
{
    foreach (['/v1/me/session', '/v1/me/sign-up'] as $path) {
        $answer = identity('POST', $path, $accessToken);
        expect($answer['status'] >= 200 && $answer['status'] < 300, sprintf('POST %s of identity answered %d: %s', $path, $answer['status'], json_encode($answer['body'])));
    }

    $deadline = microtime(true) + 60;
    do {
        $tenant = managedTenant($accessToken);
        if ($tenant !== null) {
            return $tenant;
        }
        usleep(500_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('alice manages no tenant 60 s after her sign-up');
}

/**
 * @param array{status: int, body: array<mixed>} $answer
 */
function expectProblem(array $answer, int $status, string $type, string $case): void
{
    expect($answer['status'] === $status && ($answer['body']['type'] ?? null) === $type, sprintf('%s the example API answered %d, expected the %d %s problem: %s', $case, $answer['status'], $status, $type, json_encode($answer['body'])));
}

$service = $argv[1] ?? throw new RuntimeException('usage: check-api.php <service>');
$examples = static fn(string $tenant): string => sprintf('%s/%s/v1/tenants/%s/examples', env('API_URL'), $service, $tenant);
try {
    $accessToken = aliceToken();
    $tenant = managedTenant($accessToken) ?? signUp($accessToken);
    $key = 'Idempotency-Key: ' . bin2hex(random_bytes(16));
    $bearer = 'Authorization: Bearer ' . $accessToken;

    expectProblem(jsonRequest('POST', $examples($tenant), EXAMPLE, [$key]), 401, 'unauthenticated', 'without a token');
    expectProblem(jsonRequest('POST', $examples($tenant), EXAMPLE, [$key, 'Authorization: Bearer not-a-token']), 401, 'unauthenticated', 'with a string that is no token');
    expectProblem(jsonRequest('POST', $examples(FOREIGN_TENANT), EXAMPLE, [$key, $bearer]), 403, 'tenant-access-revoked', 'for a tenant of others');
    echo "without a token, or with a string that is no token, the example API answers the 401 unauthenticated problem, and for a tenant of others the 403 of the membership gate\n";

    $created = jsonRequest('POST', $examples($tenant), EXAMPLE, [$key, $bearer]);
    expect($created['status'] === 201 && ($created['body']['name'] ?? null) === EXAMPLE['name'], sprintf('with the access token of alice, POST of an example answered %d: %s', $created['status'], json_encode($created['body'])));
    $read = jsonRequest('GET', $examples($tenant) . '/' . text($created['body'], 'id'), headers: [$bearer]);
    expect($read['status'] === 200 && $read['body'] === $created['body'], sprintf('with the access token of alice, GET of the example answered %d: %s', $read['status'], json_encode($read['body'])));
    printf("with an access token of the development provider, alice creates an example in her tenant %s and reads it back\n", $tenant);
} catch (Throwable $failure) {
    printf("%s\n", $failure->getMessage());
    exit(1);
}
