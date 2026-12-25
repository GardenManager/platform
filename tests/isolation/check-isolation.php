<?php

declare(strict_types=1);

// The client side of `make test-isolation` that is no load, from a container of the dev base image:
//   php check-isolation.php setup <file>   signs alice and bob in at authentik, stores an active tenant for each, of
//                                          its own organization and with the owner membership of its user and its
//                                          tuple of OpenFGA, and a tenant of another organization that the user
//                                          administers without a membership, and writes the tenants, their access
//                                          tokens and principals to <file> for the load
//   php check-isolation.php tokens <file>  signs both in again and writes their new access tokens to <file>
//   php check-isolation.php verify <file>  checks that each tenant's row holds only what its own requests wrote and
//                                          that the other tenant's request wrote nothing into it
//   php check-isolation.php remove <file>  deletes the tenants with their memberships, their tuples, their
//                                          organizations and their admins
// with AUTHENTIK_URL, DEV_USER_PASSWORD, WEB_OIDC_CLIENT_SECRET, CELL_NAMESPACE, IDENTITY_DATABASE_URL, the PDO DSN of
// the app role of identity, and the OPENFGA_* settings of make fga-apply set. tests/isolation/check-isolation.sh runs
// it.

require '/docker/authentik/api.php';
require '/tests/login/web.php';

const USERS = ['alice', 'bob'];
const CLIENT = 'web';
const REDIRECT_URI = 'https://app.gm.localtest.me/oidc/callback';
const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

/**
 * A new ULID, in its canonical form and in the RFC 4122 form a column of identity holds.
 *
 * @return array{string, string}
 */
function newUlid(): array
{
    $bytes = substr(pack('J', (int) (microtime(true) * 1000)), 2) . random_bytes(10);
    $bits = '00';
    foreach (str_split($bytes) as $byte) {
        $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
    }
    $ulid = implode('', array_map(static fn(string $five): string => CROCKFORD[bindec($five)], str_split($bits, 5)));
    $hex = bin2hex($bytes);

    return [$ulid, sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20))];
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * Signs a user in and runs the authorization code flow with PKCE of web, without web.
 */
function accessToken(string $user): string
{
    $base = env('AUTHENTIK_URL');
    $browser = new Client($base);
    signIn($browser, $user, env('DEV_USER_PASSWORD'));
    $verifier = base64url(random_bytes(32));
    $state = base64url(random_bytes(16));
    $response = $browser->request('GET', '/application/o/authorize/?' . http_build_query([
        'client_id' => CLIENT,
        'response_type' => 'code',
        'redirect_uri' => REDIRECT_URI,
        'scope' => 'openid email profile',
        'state' => $state,
        'code_challenge' => base64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ]), follow: false);
    $callback = query($response['location'] ?? '');
    expect(($callback['state'] ?? null) === $state && isset($callback['code']), sprintf('the authorization of %s answered %d to %s', $user, $response['status'], $response['location'] ?? 'nowhere'));
    $tokens = new Client($base)->form('/application/o/token/', [
        'grant_type' => 'authorization_code',
        'code' => $callback['code'],
        'redirect_uri' => REDIRECT_URI,
        'code_verifier' => $verifier,
    ], ['Authorization: Basic ' . base64_encode(CLIENT . ':' . env('WEB_OIDC_CLIENT_SECRET'))]);

    return text($tokens, 'access_token');
}

/**
 * Writes or deletes the tuples in one Write of the OpenFGA store that identity reads; a tuple that exists, or a missing
 * one, is no error.
 *
 * @param 'writes'|'deletes'                                          $kind
 * @param list<array{user: string, relation: string, object: string}> $tuples
 */
function tuples(string $kind, array $tuples): void
{
    if ([] === $tuples) {
        return;
    }
    $curl = curl_init(sprintf('%s/stores/%s/write', rtrim(env('OPENFGA_API_URL'), '/'), env('OPENFGA_STORE_ID')));
    expect($curl !== false, 'curl_init() failed');
    $option = 'writes' === $kind ? ['on_duplicate' => 'ignore'] : ['on_missing' => 'ignore'];
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['authorization_model_id' => env('OPENFGA_MODEL_ID'), $kind => ['tuple_keys' => $tuples, ...$option]], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $answer = curl_exec($curl);
    expect(is_string($answer), sprintf('The Write of OpenFGA failed: %s', curl_error($curl)));
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    expect(200 === $status, sprintf('The Write of OpenFGA answered %d: %s', $status, substr($answer, 0, 300)));
}

/**
 * The tuple that makes the user of a tenant of the run its owner, as identity writes it for an owner membership.
 *
 * @param array{id: string, principal?: string} $tenant
 *
 * @return list<array{user: string, relation: string, object: string}>
 */
function ownerTuple(array $tenant): array
{
    return isset($tenant['principal']) ? [['user' => 'user:' . $tenant['principal'], 'relation' => 'owner', 'object' => 'tenant:' . $tenant['id']]] : [];
}

function database(): PDO
{
    return new PDO(env('IDENTITY_DATABASE_URL'), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/**
 * Runs $work in a transaction of the tenant, as the tenant transaction of identity does.
 *
 * @template T
 *
 * @param callable(PDO): T $work
 *
 * @return T
 */
function inTenant(PDO $database, string $uuid, callable $work): mixed
{
    $database->beginTransaction();
    try {
        $database->prepare("SELECT set_config('app.tenant_id', ?, true)")->execute([$uuid]);
        $result = $work($database);
        $database->commit();
    } catch (Throwable $exception) {
        $database->rollBack();

        throw $exception;
    }

    return $result;
}

/**
 * @return array{tenants: list<array{user: string, id: string, uuid: string, organization: string, administered: string, administeredUuid: string, principal: string, token: string}>}
 */
function load(string $file): array
{
    $run = json_decode((string) file_get_contents($file), true);
    expect(is_array($run) && is_array($run['tenants'] ?? null), sprintf('%s holds no run of the isolation suite', $file));

    // @phpstan-ignore return.type
    return $run;
}

/**
 * @param array<mixed> $run
 */
function save(string $file, array $run): void
{
    expect(file_put_contents($file, json_encode($run, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) !== false, sprintf('%s cannot be written', $file));
}

/**
 * @param array<string, mixed> $tenant
 *
 * @return array<string, mixed>
 */
function signedIn(array $tenant): array
{
    $token = accessToken((string) $tenant['user']);
    $subject = claims($token)['sub'] ?? null;
    expect(is_string($subject), sprintf('the access token of %s has no subject', (string) $tenant['user']));

    return ['token' => $token, 'principal' => uuid5(env('CELL_NAMESPACE'), $subject)] + $tenant;
}

function setup(string $file): void
{
    $database = database();
    $now = gmdate(DATE_ATOM);
    $tenants = [];
    foreach (USERS as $user) {
        $signedIn = signedIn(['user' => $user]);
        [$organization, $organizationUuid] = newUlid();
        [$id, $uuid] = newUlid();
        [, $membershipUuid] = newUlid();
        $database->prepare('INSERT INTO app_user (principal_id, created_at, updated_at) VALUES (?, ?, ?) ON CONFLICT (principal_id) DO NOTHING')->execute([$signedIn['principal'], $now, $now]);
        $database->prepare('INSERT INTO organization (id, name, created_at) VALUES (?, ?, ?)')->execute([$organizationUuid, sprintf('Isolation of %s', $user), $now]);
        [$administered, $administeredUuid] = newUlid();
        [, $administeredOrganizationUuid] = newUlid();
        $tenants[] = [
            'user' => $user,
            'id' => $id,
            'uuid' => $uuid,
            'organization' => $organization,
            'organizationUuid' => $organizationUuid,
            'administered' => $administered,
            'administeredUuid' => $administeredUuid,
            'administeredOrganizationUuid' => $administeredOrganizationUuid,
        ];
        save($file, ['tenants' => $tenants]);
        inTenant($database, $uuid, static function (PDO $database) use ($uuid, $organizationUuid, $membershipUuid, $id, $signedIn, $now): void {
            $database->prepare('INSERT INTO tenant (tenant_id, organization_id, name, founder_id, workflow_run, run_started_at, run_ended_at, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$uuid, $organizationUuid, sprintf('%s initial', $id), $signedIn['principal'], newUlid()[1], $now, $now, 'active', $now, $now]);
            $database->prepare('INSERT INTO membership (tenant_id, id, user_id, role, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$uuid, $membershipUuid, $signedIn['principal'], 'owner', $now]);
        });
        $tenants[array_key_last($tenants)] += $signedIn;
        save($file, ['tenants' => $tenants]);
        tuples('writes', ownerTuple($tenants[array_key_last($tenants)]));
        $database->prepare('INSERT INTO organization (id, name, created_at) VALUES (?, ?, ?)')->execute([$administeredOrganizationUuid, sprintf('Administered by %s', $user), $now]);
        $database->prepare('INSERT INTO organization_admin (id, organization_id, user_id, created_at) VALUES (?, ?, ?, ?)')->execute([newUlid()[1], $administeredOrganizationUuid, $signedIn['principal'], $now]);
        inTenant($database, $administeredUuid, static function (PDO $database) use ($administeredUuid, $administeredOrganizationUuid, $administered, $signedIn, $now): void {
            $database->prepare('INSERT INTO tenant (tenant_id, organization_id, name, founder_id, workflow_run, run_started_at, run_ended_at, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$administeredUuid, $administeredOrganizationUuid, sprintf('%s administered', $administered), $signedIn['principal'], newUlid()[1], $now, $now, 'active', $now, $now]);
        });
    }
    printf("stored the tenants %s of alice and %s of bob\n", $tenants[0]['id'], $tenants[1]['id']);
}

function tokens(string $file): void
{
    $run = load($file);
    $run['tenants'] = array_map(signedIn(...), $run['tenants']);
    save($file, $run);
}

function verify(string $file): bool
{
    $database = database();
    $whole = true;
    foreach (load($file)['tenants'] as $tenant) {
        $rows = inTenant($database, $tenant['uuid'], static function (PDO $database): array {
            $rows = $database->query('SELECT tenant_id, name FROM tenant ORDER BY tenant_id');
            expect($rows !== false, 'the rows of the tenant cannot be read');

            return $rows->fetchAll(PDO::FETCH_ASSOC);
        });
        $name = (string) ($rows[0]['name'] ?? '');
        $own = count($rows) === 1 && $rows[0]['tenant_id'] === $tenant['uuid'] && preg_match(sprintf('/^%s (initial|[0-9a-f]{16} \d+)$/', $tenant['id']), $name) === 1;
        printf("%s the row of the tenant of %s holds only what its own requests committed: %s\n", $own ? 'ok' : 'FAIL', $tenant['user'], json_encode($rows, JSON_THROW_ON_ERROR));
        $whole = $whole && $own;
    }

    return $whole;
}

function remove(string $file): void
{
    $database = database();
    foreach (load($file)['tenants'] as $tenant) {
        tuples('deletes', ownerTuple($tenant));
        inTenant($database, $tenant['uuid'], static function (PDO $database): void {
            $database->exec('DELETE FROM membership');
            $database->exec('DELETE FROM tenant');
        });
        $database->prepare('DELETE FROM organization WHERE id = ?')->execute([$tenant['organizationUuid'] ?? '']);
        if (isset($tenant['administeredUuid'])) {
            inTenant($database, $tenant['administeredUuid'], static fn(PDO $database): int|false => $database->exec('DELETE FROM tenant'));
        }
        if (isset($tenant['administeredOrganizationUuid'])) {
            $database->prepare('DELETE FROM organization_admin WHERE organization_id = ?')->execute([$tenant['administeredOrganizationUuid']]);
            $database->prepare('DELETE FROM organization WHERE id = ?')->execute([$tenant['administeredOrganizationUuid']]);
        }
    }
}

[, $command, $file] = $argv + [null, null, null];
expect(is_string($file), 'usage: php check-isolation.php setup|tokens|verify|remove <file>');
match ($command) {
    'setup' => setup($file),
    'tokens' => tokens($file),
    'verify' => exit(verify($file) ? 0 : 1),
    'remove' => remove($file),
    default => throw new RuntimeException(sprintf('Unknown command "%s"', (string) $command)),
};
