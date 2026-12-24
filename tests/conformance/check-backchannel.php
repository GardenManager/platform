<?php

declare(strict_types=1);

// Pins what the back-channel logout of a provider sends, and what Symfony's oidc_login would make of it:
//   php check-backchannel.php <profile>, from the container of the conformance check.
// web does not use back-channel logout. The provider posts the logout tokens of a client of its own to this container;
// each is verified and validated with the classes behind the option backchannel_logout, from the dependencies of web.

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcSignatureVerifier;
use Symfony\Component\Security\Http\Oidc\OidcBackChannelLogout;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Component\Security\Http\Oidc\OidcEndedSessions;
use Symfony\Component\Security\Http\Oidc\OidcLogoutToken;

require '/srv/gm/apps/web/vendor/autoload.php';
require '/docker/authentik/api.php';
require '/tests/login/web.php';
require '/tests/conformance/providers.php';

const PORT = 8080;
/** Seconds a logout token may take. */
const ARRIVAL = 20.0;
/** Seconds after which no further logout token is expected. */
const SILENCE = 1.0;
const LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';
const TEMPORARY_USER = 'conformance-back-channel';

/**
 * Takes the logout tokens that the provider posts to this container.
 */
final readonly class LogoutReceiver
{
    /** @var resource */
    private mixed $socket;

    public function __construct()
    {
        $socket = stream_socket_server('tcp://0.0.0.0:' . PORT);
        expect(is_resource($socket), 'cannot listen for the logout tokens');
        $this->socket = $socket;
    }

    public function uri(): string
    {
        return sprintf('http://%s:%d/', gethostbyname((string) gethostname()), PORT);
    }

    /**
     * The next logout token, answered with a 200, or null when none comes in time.
     */
    public function next(float $seconds): ?string
    {
        $connection = @stream_socket_accept($this->socket, $seconds);
        if ($connection === false) {
            return null;
        }
        stream_set_timeout($connection, 5);
        $head = '';
        while (is_string($line = fgets($connection)) && trim($line) !== '') {
            $head .= $line;
        }
        $length = preg_match('/^content-length:\s*(\d+)/im', $head, $match) === 1 ? (int) $match[1] : 0;
        parse_str($length > 0 ? (string) stream_get_contents($connection, $length) : '', $fields);
        fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($connection);
        $token = $fields['logout_token'] ?? null;
        expect(str_starts_with($head, 'POST ') && is_string($token), 'the provider sent something else than a POST with a logout_token');

        return $token;
    }

    /**
     * The one logout token that a logout sends.
     */
    public function only(): string
    {
        $token = $this->next(ARRIVAL);
        expect($token !== null, sprintf('no logout token arrived within %d s', ARRIVAL));
        expect($this->next(SILENCE) === null, 'more than one logout token arrived');

        return $token;
    }
}

/**
 * Hands the token to Symfony as the endpoint of oidc_login does.
 *
 * @return string|null why it is refused, or null when Symfony takes it and then refuses the sessions of its sid
 */
function refusal(string $token, string $clientId): ?string
{
    static $discovery = null;
    static $verifier = null;
    if (!$discovery instanceof OidcDiscovery || !$verifier instanceof OidcSignatureVerifier) {
        $client = HttpClient::create(['timeout' => 10]);
        $cache = new ArrayAdapter();
        $discovery = new OidcDiscovery($client, $cache, env('OIDC_DISCOVERY_URL'), env('OIDC_ISSUER'));
        $verifier = new OidcSignatureVerifier($discovery, $cache, $client);
    }
    $ended = new OidcEndedSessions(new ArrayAdapter(), 'main', 60);
    try {
        new OidcBackChannelLogout($verifier, new OidcLogoutToken(new NativeClock()), $discovery, $clientId, $ended)->logout($token);
    } catch (AuthenticationException $exception) {
        return $exception->getMessage();
    }
    expect($ended->has(sid($token)), 'Symfony took the logout token and did not record its sid');

    return null;
}

/**
 * @return array<mixed>
 */
function jwsHeader(string $jws): array
{
    $header = json_decode((string) base64_decode(strtr((string) strtok($jws, '.'), '-_', '+/'), true), true);
    expect(is_array($header), 'the header of the logout token is not a JSON object');

    return $header;
}

function sid(string $jws): string
{
    return text(claims($jws), 'sid');
}

/**
 * The tokens of a login of alice for a client.
 *
 * @param Closure(string): string $authorize
 *
 * @return array<mixed>
 */
function tokensOf(string $clientId, string $secret, Closure $authorize): array
{
    return codeFlow(text(discovery(), 'authorization_endpoint'), text(discovery(), 'token_endpoint'), $clientId, $secret, $authorize);
}

/**
 * A logout of web at the provider reaches the other client of the same session.
 */
function checkLogoutOfAnotherClient(Provider $provider, string $profile, string $secret, LogoutReceiver $receiver): string
{
    $tokens = tokensOf(BACK_CHANNEL_CLIENT, $secret, $provider->signIn(...));
    $idToken = text($tokens, 'id_token');
    $web = tokensOf(env('OIDC_CLIENT_ID'), env('WEB_OIDC_CLIENT_SECRET'), $provider->signInAgain(...));
    expect(sid($idToken) === sid(text($web, 'id_token')), 'two clients of one session at the provider got another sid each');

    $provider->endSession(text(discovery(), 'end_session_endpoint') . '?' . http_build_query([
        'id_token_hint' => text($web, 'id_token'),
        'post_logout_redirect_uri' => env('APP_URL') . '/signed-out',
        'state' => 'check',
    ]));
    $token = $receiver->only();

    $claims = claims($token);
    $names = array_keys($claims);
    sort($names);
    [$type, $expected] = match ($profile) {
        'authentik' => ['logout+jwt', ['aud', 'events', 'exp', 'iat', 'iss', 'jti', 'sid', 'sub']],
        'hydra' => ['JWT', ['aud', 'events', 'iat', 'iss', 'jti', 'sid']],
        default => throw new RuntimeException(sprintf('no expected logout token for the profile %s', $profile)),
    };
    expect($names === $expected, sprintf('the logout token has the claims %s', implode(', ', $names)));
    expect(field(jwsHeader($token), 'typ') === $type, sprintf('the logout token has the type %s', json_encode(jwsHeader($token)['typ'] ?? null)));
    expect(field($claims, 'iss') === env('OIDC_ISSUER') && (array) field($claims, 'aud') === [BACK_CHANNEL_CLIENT], 'the logout token has another issuer or audience');
    expect(array_keys(nested($claims, 'events')) === [LOGOUT_EVENT], 'the logout token names another event');
    expect(sid($token) === sid($idToken), 'the logout token names another session than the ID token');
    expect(!isset($claims['sub']) || $claims['sub'] === field(claims($idToken), 'sub'), 'the logout token names another subject than the ID token');

    $refusal = refusal($token, BACK_CHANNEL_CLIENT);
    if (isset($claims['exp'])) {
        expect($refusal === null, sprintf('Symfony refuses the logout token: %s', $refusal ?? ''));
        expect($claims['exp'] - $claims['iat'] === 300, 'the logout token does not live as long as an access token');
        expect(refusal($token, 'another-client') !== null, 'Symfony takes the logout token of another client');
        expect(refusal($idToken, BACK_CHANNEL_CLIENT) !== null, 'Symfony takes an ID token for a logout token');
        expect(refusal(substr($token, 0, -8) . 'AAAAAAAA', BACK_CHANNEL_CLIENT) !== null, 'Symfony takes a logout token with another signature');
        $verdict = 'Symfony takes it';
    } else {
        expect(str_contains($refusal ?? '', 'mandatory: exp'), sprintf('Symfony does not refuse the logout token for its missing exp: %s', $refusal ?? 'it takes it'));
        $verdict = 'Symfony refuses it, because it has no exp';
    }

    $refresh = new Client('')->form(text(discovery(), 'token_endpoint'), ['grant_type' => 'refresh_token', 'refresh_token' => text($tokens, 'refresh_token')], [
        'Authorization: Basic ' . base64_encode(BACK_CHANNEL_CLIENT . ':' . $secret),
    ]);
    expect(isset($refresh['access_token']), 'the provider refuses a refresh after its session ended');

    return sprintf('a logout of web sends the other client of the session a token of the type %s with %s; %s; a refresh is still granted', $type, implode(', ', $names), $verdict);
}

function checkSessionEndedByAdmin(Provider $provider, string $secret, LogoutReceiver $receiver): string
{
    $idToken = text(tokensOf(BACK_CHANNEL_CLIENT, $secret, $provider->signIn(...)), 'id_token');
    $provider->endSessionAsAdmin(sid($idToken));
    expect(sid($receiver->only()) === sid($idToken), 'the logout token names another session');

    return 'a session that an administrator ends sends a logout token';
}

/**
 * Hydra ends the sessions of a subject without a logout token: the one that comes belongs to the later session.
 */
function checkSubjectEndedAtHydra(HydraProvider $provider, string $secret, LogoutReceiver $receiver): string
{
    $request = null;
    $first = tokensOf(BACK_CHANNEL_CLIENT, $secret, static function (string $authorizationRequest) use ($provider, &$request): string {
        $request = $authorizationRequest;

        return $provider->signIn($authorizationRequest);
    });
    expect(is_string($request) && !$provider->asksForLogin($request), 'hydra keeps no session of alice after her login, so the check would show nothing');
    $provider->endSessionsOfSubject();
    expect($provider->asksForLogin($request), 'hydra did not end the session of its subject');

    $idToken = text(tokensOf(BACK_CHANNEL_CLIENT, $secret, $provider->signIn(...)), 'id_token');
    $provider->endSessionAsAdmin(sid($idToken));
    $ended = sid($receiver->only());
    expect($ended !== sid(text($first, 'id_token')) && $ended === sid($idToken), 'ending every session of the subject sent a logout token');

    return 'ending every session of a subject at once sends none';
}

/**
 * authentik tells a client of its own logout at the end-session request, before the flow that ends the session.
 */
function checkOwnLogoutAtAuthentik(Provider $provider, string $secret, LogoutReceiver $receiver): string
{
    $sid = sid($idToken = text(tokensOf(BACK_CHANNEL_CLIENT, $secret, $provider->signIn(...)), 'id_token'));
    $flow = $provider->signInAgain(endSessionRequest(BACK_CHANNEL_CLIENT, $idToken));
    expect(str_starts_with($flow, '/if/flow/'), sprintf('authentik answered the end-session request with %s', $flow));
    expect(sid($receiver->only()) === $sid, 'the logout token names another session');
    $next = sid(text(tokensOf(BACK_CHANNEL_CLIENT, $secret, $provider->signInAgain(...)), 'id_token'));
    expect($next === $sid, 'the session that the flow did not end yet has another sid now');

    return 'a logout of the client itself sends a token before the flow ends the session; when the browser never runs the flow, the next login needs no password and has the same sid';
}

function endSessionRequest(string $slug, string $idToken): string
{
    return sprintf('%s/application/o/%s/end-session/?%s', env('AUTHENTIK_URL'), $slug, http_build_query(['id_token_hint' => $idToken]));
}

/**
 * A user of its own at authentik, so that alice stays active. The logout of a client whose flow has no user logout stage
 * and a new password leave both sessions and send nothing; the deactivation ends them.
 */
function checkDeactivatedUserAtAuthentik(AuthentikProvider $provider, string $secret, LogoutReceiver $receiver): string
{
    $base = env('AUTHENTIK_URL');
    $api = new Client($base, env('AUTHENTIK_TOKEN'));
    $delete = static function () use ($api): void {
        foreach (lookup($api, '/api/v3/core/users/?username=' . TEMPORARY_USER) as $user) {
            $api->delete(sprintf('/api/v3/core/users/%s/', is_array($user) ? (string) field($user, 'pk') : '?'));
        }
    };
    $delete();
    try {
        $user = $api->post('/api/v3/core/users/', ['username' => TEMPORARY_USER, 'name' => 'Back Channel', 'email' => TEMPORARY_USER . '@example.com', 'type' => 'internal', 'path' => 'users']);
        $path = sprintf('/api/v3/core/users/%s/', (string) field($user, 'pk'));
        $setPassword = static function () use ($api, $path): string {
            $password = base64url(random_bytes(16));
            $answer = $api->request('POST', $path . 'set_password/', json_encode(['password' => $password], JSON_THROW_ON_ERROR), ['Content-Type: application/json']);
            expect($answer['status'] === 204, sprintf('setting the password answered %d', $answer['status']));

            return $password;
        };
        $password = $setPassword();
        $sids = [];
        foreach (['first', 'second'] as $ignored) {
            $browser = new Client($base);
            signIn($browser, TEMPORARY_USER, $password);
            $authorize = static fn(string $request): string => $browser->request('GET', $request, follow: false)['location'] ?? 'no redirect';
            $sids[] = sid(text(tokensOf(BACK_CHANNEL_CLIENT, $secret, $authorize), 'id_token'));
        }

        $other = $provider->clientWithoutLogoutStage();
        $idToken = text(tokensOf($other->clientId, $other->secret, $authorize), 'id_token');
        expect(sid($idToken) === $sids[1], 'the other client got another sid in the same browser');
        $flow = $authorize(endSessionRequest($other->clientId, $idToken));
        expect(str_starts_with($flow, '/if/flow/default-provider-invalidation-flow/'), sprintf('authentik answered the end-session request with %s', $flow));
        $browser->get('/api/v3/flows/executor/default-provider-invalidation-flow/?query=');
        $setPassword();
        expect($receiver->next(SILENCE) === null, 'a logout without a user logout stage or a new password sent a logout token');
        // The token of a session that ended may come later than that.
        $sessions = lookup($api, '/api/v3/core/authenticated_sessions/?user__username=' . TEMPORARY_USER);
        expect(count($sessions) === 2, sprintf('a logout without a user logout stage and a new password left %d of 2 sessions', count($sessions)));

        $answer = jsonRequest('PATCH', $base . $path, ['is_active' => false], ['Authorization: Bearer ' . env('AUTHENTIK_TOKEN')]);
        expect($answer['status'] === 200, sprintf('deactivating the user answered %d', $answer['status']));
        $ended = [$receiver->next(ARRIVAL), $receiver->next(ARRIVAL)];
        expect($ended[0] !== null && $ended[1] !== null, 'the deactivation did not send a logout token for each session');
        expect($receiver->next(SILENCE) === null, 'more logout tokens arrived than the user had sessions');
        $ended = [sid($ended[0]), sid($ended[1])];
        sort($ended);
        sort($sids);
        expect($ended === $sids, 'the logout tokens name other sessions than those of the user');
    } finally {
        $delete();
    }

    return 'a deactivated user sends one for each session; the logout of a client whose flow has no user logout stage and a new password send none';
}

$profile = $argv[1] ?? '';
$provider = provider($profile);
$failures = 0;
printf("== back-channel logout of %s\n", $profile);
try {
    $provider->prepare();
    $receiver = new LogoutReceiver();
    $secret = $provider->backChannelClient($receiver->uri());
    $checks = [
        'logout of another client' => static fn(): string => checkLogoutOfAnotherClient($provider, $profile, $secret, $receiver),
        'session ended by an administrator' => static fn(): string => checkSessionEndedByAdmin($provider, $secret, $receiver),
        ...match (true) {
            $provider instanceof HydraProvider => [
                'every session of a subject' => static fn(): string => checkSubjectEndedAtHydra($provider, $secret, $receiver),
            ],
            $provider instanceof AuthentikProvider => [
                'logout of the client itself' => static fn(): string => checkOwnLogoutAtAuthentik($provider, $secret, $receiver),
                'deactivated user' => static fn(): string => checkDeactivatedUserAtAuthentik($provider, $secret, $receiver),
            ],
            default => [],
        },
    ];
    foreach ($checks as $name => $check) {
        try {
            printf("ok    %s: %s\n", $name, $check());
        } catch (Throwable $exception) {
            printf("FAIL  %s: %s\n", $name, $exception->getMessage());
            ++$failures;
        }
    }
} catch (Throwable $exception) {
    printf("FAIL  back-channel logout: %s\n", $exception->getMessage());
    ++$failures;
} finally {
    $provider->cleanUp();
}

exit($failures > 0 ? 1 : 0);
