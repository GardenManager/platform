<?php

declare(strict_types=1);

// How the conformance check signs alice in at each provider and gets the access tokens of its negative cases. Only
// this file knows the providers; web, identity and audit know nothing but the settings of their profile.

const USER = 'alice';
// The value of the claim groups that claimGroup() gives and takes.
const GROUP_VALUE = 'conformance-group-claim';
const SCOPE = 'openid profile email offline_access';
// The client whose back-channel logout check-backchannel.php receives.
const BACK_CHANNEL_CLIENT = 'conformance-back-channel';

/**
 * A provider of a profile in tests/conformance/profiles, seen from the check.
 */
interface Provider
{
    /**
     * Gets the provider ready for the checks, such as the clients they need.
     */
    public function prepare(): void;

    /**
     * Signs alice in for the authorization request web redirects to, and returns the callback to web the provider
     * answers with.
     */
    public function signIn(string $authorizationRequest): string;

    /**
     * Whether the provider asks for a login for the authorization request in the browser of the last signIn(), rather
     * than answering it with the session it has there.
     */
    public function asksForLogin(string $authorizationRequest): bool;

    /**
     * Follows the end-session request web redirects to in the browser of the last signIn(), and returns where the
     * provider leads it.
     */
    public function endSession(string $endSessionRequest): string;

    /**
     * Answers the authorization request of another client in the browser of the last signIn(), and returns the callback.
     */
    public function signInAgain(string $authorizationRequest): string;

    /**
     * Creates the client BACK_CHANNEL_CLIENT, to which the provider posts its logout tokens.
     *
     * @return string its secret
     */
    public function backChannelClient(string $logoutUri): string;

    /**
     * Has the provider post the logout tokens of web to $logoutUri, until cleanUp().
     */
    public function redirectLogoutsOfWeb(string $logoutUri): void;

    /**
     * Ends the session of the last signIn() at the provider, which $sid names, as an administrator does.
     */
    public function endSessionAsAdmin(string $sid): void;

    /**
     * The value of OIDC_SUBJECT_CLAIM the provider issues for alice, read from the provider itself.
     */
    public function subject(): string;

    /**
     * The display name identity derives from the claims of alice.
     */
    public function displayName(): string;

    public function email(): string;

    /**
     * An access token of alice that identity accepts, until it expires in a few seconds.
     */
    public function expiringToken(): IssuedToken;

    /**
     * An access token of alice for the client of web whose claims carry an email the provider verified, with which
     * identity signs her up.
     */
    public function tokenWithVerifiedEmail(): string;

    /**
     * An access token of alice for the client of web, signed by the provider with an issuer other than OIDC_ISSUER;
     * null when the provider issues no JWT access tokens.
     */
    public function tokenOfAnotherIssuer(): ?string;

    /**
     * An access token of alice for a client outside OIDC_AUDIENCES, signed by the provider; null when the provider
     * issues no JWT access tokens.
     */
    public function tokenOfAnotherClient(): ?string;

    /**
     * The client that OIDC_SERVICE_CLIENTS maps to audit.
     */
    public function serviceClient(): ServiceCredentials;

    /**
     * A client whose tokens the APIs refuse for their audience.
     */
    public function serviceClientOfAnotherAudience(): ServiceCredentials;

    /**
     * Lets the claim groups of the later tokens of alice hold GROUP_VALUE, or not.
     */
    public function claimGroup(bool $held): void;

    /**
     * Removes what prepare(), claimGroup() and the tokens left at the provider.
     */
    public function cleanUp(): void;
}

final readonly class IssuedToken
{
    public function __construct(
        public string $accessToken,
        public int $expiresAt,
    ) {}
}

/**
 * What a service takes from its environment to get access tokens with the client credentials grant.
 */
final readonly class ServiceCredentials
{
    /**
     * @param string $audience empty when the client asks for none
     */
    public function __construct(
        public string $clientId,
        public string $secret,
        public string $audience,
    ) {}
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * A JSON request without cookies.
 *
 * @param array<mixed>|null $body
 * @param list<string>      $headers
 *
 * @return array{status: int, body: array<mixed>}
 */
function jsonRequest(string $method, string $url, ?array $body = null, array $headers = []): array
{
    $curl = curl_init($url);
    expect($curl !== false, 'curl_init() failed');
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', ...$headers],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    $answer = curl_exec($curl);
    expect(is_string($answer), sprintf('%s %s failed: %s', $method, $url, curl_error($curl)));
    $decoded = $answer === '' ? [] : json_decode($answer, true);

    return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => is_array($decoded) ? $decoded : ['raw' => substr($answer, 0, 200)]];
}

/**
 * The authorization code flow with PKCE for a client: $authorize signs alice in for the authorization request and
 * returns the redirect to the callback; the code is exchanged at $tokenEndpoint with client_secret_basic.
 *
 * @param Closure(string): string $authorize
 *
 * @return array<mixed> the token response
 */
function codeFlow(string $authorizationEndpoint, string $tokenEndpoint, string $clientId, string $secret, Closure $authorize): array
{
    $redirectUri = env('APP_URL') . '/oidc/callback';
    $verifier = base64url(random_bytes(32));
    $state = base64url(random_bytes(16));
    $location = $authorize($authorizationEndpoint . '?' . http_build_query([
        'client_id' => $clientId,
        'response_type' => 'code',
        'redirect_uri' => $redirectUri,
        'scope' => SCOPE,
        'state' => $state,
        'nonce' => base64url(random_bytes(16)),
        'code_challenge' => base64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ]));
    expect(str_starts_with($location, $redirectUri . '?'), sprintf('the authorization request of %s ended at %s', $clientId, $location));
    $callback = query($location);
    expect(($callback['state'] ?? null) === $state && isset($callback['code']), sprintf('the callback of %s carries no code for its state: %s', $clientId, $location));

    try {
        return new Client('')->form($tokenEndpoint, [
            'grant_type' => 'authorization_code',
            'code' => $callback['code'],
            'redirect_uri' => $redirectUri,
            'code_verifier' => $verifier,
        ], ['Authorization: Basic ' . base64_encode(rawurlencode($clientId) . ':' . rawurlencode($secret))]);
    } catch (RuntimeException $exception) {
        throw new RuntimeException(sprintf('the token request of %s failed: %s', $clientId, $exception->getMessage()), previous: $exception);
    }
}

/**
 * Authentik in issuer mode global, provisioned by the blueprints in docker/authentik.
 */
final class AuthentikProvider implements Provider
{
    private const string NAME = 'Alice Example';
    private const string EMAIL = 'alice@example.com';
    // A temporary client like web, created and deleted through the API.
    private const string OTHER_CLIENT = 'conformance-other-client';
    private const string OTHER_SERVICE = 'conformance-other-service';

    private readonly string $base;
    private readonly Client $api;
    private ?string $validity = null;
    private ?string $logoutUri = null;
    private ?Client $browser = null;

    public function __construct()
    {
        $this->base = env('AUTHENTIK_URL');
        $this->api = new Client($this->base, env('AUTHENTIK_TOKEN'));
    }

    public function prepare(): void
    {
        $this->cleanUp();
    }

    public function signIn(string $authorizationRequest): string
    {
        $this->browser = new Client($this->base);
        signIn($this->browser, USER, env('DEV_USER_PASSWORD'));

        return $this->browser->request('GET', $authorizationRequest, follow: false)['location'] ?? 'no redirect';
    }

    public function asksForLogin(string $authorizationRequest): bool
    {
        $location = $this->browser()->request('GET', $authorizationRequest, follow: false)['location'] ?? 'no redirect';
        if (str_starts_with($location, env('APP_URL') . '/oidc/callback?')) {
            return false;
        }
        expect(str_starts_with($location, '/if/flow/default-authentication-flow/'), sprintf('authentik answered the authorization request with %s, neither the callback nor its login', (string) strtok($location, '?')));

        return true;
    }

    public function endSession(string $endSessionRequest): string
    {
        $flow = $this->browser()->request('GET', $endSessionRequest, follow: false)['location'] ?? 'no redirect';
        expect(preg_match('#/if/flow/([a-z-]+)/#', $flow, $match) === 1, sprintf('authentik answered the end-session request with %s, not with a flow', $flow));
        // What the page of the flow does.
        $stage = $this->browser()->get(sprintf('/api/v3/flows/executor/%s/?query=', $match[1]));
        expect(field($stage, 'component') === 'xak-flow-redirect', sprintf('the flow %s asks for %s', $match[1], json_encode(field($stage, 'component'))));

        return text($stage, 'to');
    }

    public function signInAgain(string $authorizationRequest): string
    {
        return $this->browser()->request('GET', $authorizationRequest, follow: false)['location'] ?? 'no redirect';
    }

    public function backChannelClient(string $logoutUri): string
    {
        return $this->createClient(BACK_CHANNEL_CLIENT, null, ['logout_uri' => $logoutUri, 'logout_method' => 'backchannel']);
    }

    public function redirectLogoutsOfWeb(string $logoutUri): void
    {
        $this->logoutUri = text(one($this->api, '/api/v3/providers/oauth2/?client_id=' . rawurlencode(env('OIDC_CLIENT_ID'))), 'logout_uri');
        $this->patchProvider(['logout_uri' => $logoutUri]);
    }

    /**
     * Creates a client whose invalidation flow has no user logout stage.
     *
     * @return ServiceCredentials without an audience
     */
    public function clientWithoutLogoutStage(): ServiceCredentials
    {
        $flow = one($this->api, '/api/v3/flows/instances/?slug=default-provider-invalidation-flow');

        return new ServiceCredentials(self::OTHER_CLIENT, $this->createClient(self::OTHER_CLIENT, null, ['invalidation_flow' => text($flow, 'pk')]), '');
    }

    public function endSessionAsAdmin(string $sid): void
    {
        // The API does not tell which session a sid names; the browser of the last signIn() sees which one is its own. The
        // others stay, since authentik deletes the access tokens of a session with it.
        $sessions = array_filter(lookup($this->browser(), '/api/v3/core/authenticated_sessions/?page_size=100'), static fn(mixed $session): bool => is_array($session) && field($session, 'current') === true);
        $session = array_shift($sessions);
        expect(is_array($session), 'authentik lists no current session of the browser');
        $this->api->delete(sprintf('/api/v3/core/authenticated_sessions/%s/', text($session, 'uuid')));
    }

    public function subject(): string
    {
        expect(env('OIDC_SUBJECT_CLAIM') === 'sub', sprintf('the check knows the subject of alice only in sub, not in %s', env('OIDC_SUBJECT_CLAIM')));

        // Subject mode user UUID.
        return text(one($this->api, '/api/v3/core/users/?username=' . USER), 'uuid');
    }

    public function displayName(): string
    {
        return self::NAME;
    }

    public function email(): string
    {
        return self::EMAIL;
    }

    public function expiringToken(): IssuedToken
    {
        $provider = one($this->api, '/api/v3/providers/oauth2/?client_id=' . rawurlencode(env('OIDC_CLIENT_ID')));
        $this->validity = text($provider, 'access_token_validity');
        $this->patchProvider(['access_token_validity' => 'seconds=8']);
        try {
            $tokens = $this->codeFlow(env('OIDC_CLIENT_ID'), env('WEB_OIDC_CLIENT_SECRET'), $this->base);
        } finally {
            $this->restoreValidity();
        }
        $accessToken = text($tokens, 'access_token');
        $expiresAt = claims($accessToken)['exp'] ?? null;
        expect(is_int($expiresAt), 'the access token has no exp');

        return new IssuedToken($accessToken, $expiresAt);
    }

    public function tokenWithVerifiedEmail(): string
    {
        // The email scope mapping of the blueprints marks the email of alice verified.
        return text($this->codeFlow(env('OIDC_CLIENT_ID'), env('WEB_OIDC_CLIENT_SECRET'), $this->base), 'access_token');
    }

    public function tokenOfAnotherIssuer(): string
    {
        // Authentik builds iss from the host its token endpoint is called at.
        return text($this->codeFlow(env('OIDC_CLIENT_ID'), env('WEB_OIDC_CLIENT_SECRET'), env('AUTHENTIK_INTERNAL_URL')), 'access_token');
    }

    public function tokenOfAnotherClient(): string
    {
        return text($this->codeFlow(self::OTHER_CLIENT, $this->createClient(self::OTHER_CLIENT), $this->base), 'access_token');
    }

    public function serviceClient(): ServiceCredentials
    {
        return new ServiceCredentials('service-audit', env('AUDIT_SERVICE_CLIENT_SECRET'), '');
    }

    public function serviceClientOfAnotherAudience(): ServiceCredentials
    {
        // Authentik writes the client into aud, whatever audience the client asks for.
        return new ServiceCredentials(self::OTHER_SERVICE, $this->createClient(self::OTHER_SERVICE, ['client_credentials']), '');
    }

    /**
     * Creates a client like web.
     *
     * @param list<string>|null     $grantTypes those of web for null
     * @param array<string, string> $settings   of the provider, besides those of web
     *
     * @return string its secret
     */
    private function createClient(string $clientId, ?array $grantTypes = null, array $settings = []): string
    {
        $web = one($this->api, '/api/v3/providers/oauth2/?client_id=' . rawurlencode(env('OIDC_CLIENT_ID')));
        $secret = base64url(random_bytes(32));
        $provider = $this->api->post('/api/v3/providers/oauth2/', [
            'name' => $clientId,
            'authorization_flow' => field($web, 'authorization_flow'),
            'invalidation_flow' => field($web, 'invalidation_flow'),
            'client_type' => 'confidential',
            'client_id' => $clientId,
            'client_secret' => $secret,
            'grant_types' => $grantTypes ?? field($web, 'grant_types'),
            'redirect_uris' => [['matching_mode' => 'strict', 'url' => env('APP_URL') . '/oidc/callback', 'redirect_uri_type' => 'authorization']],
            'signing_key' => field($web, 'signing_key'),
            'access_token_validity' => field($web, 'access_token_validity'),
            'property_mappings' => field($web, 'property_mappings'),
            'issuer_mode' => field($web, 'issuer_mode'),
            'sub_mode' => field($web, 'sub_mode'),
            ...$settings,
        ]);
        $this->api->post('/api/v3/core/applications/', ['name' => $clientId, 'slug' => $clientId, 'provider' => field($provider, 'pk')]);

        return $secret;
    }

    public function claimGroup(bool $held): void
    {
        foreach (lookup($this->api, '/api/v3/core/groups/?name=' . GROUP_VALUE) as $group) {
            $this->api->delete(sprintf('/api/v3/core/groups/%s/', is_array($group) ? (string) field($group, 'pk') : '?'));
        }
        if ($held) {
            $this->api->post('/api/v3/core/groups/', ['name' => GROUP_VALUE, 'users' => [field(one($this->api, '/api/v3/core/users/?username=' . USER), 'pk')]]);
        }
    }

    public function cleanUp(): void
    {
        $this->restoreValidity();
        if ($this->logoutUri !== null) {
            $this->patchProvider(['logout_uri' => $this->logoutUri]);
            $this->logoutUri = null;
        }
        $this->claimGroup(false);
        foreach ([self::OTHER_CLIENT, self::OTHER_SERVICE, BACK_CHANNEL_CLIENT] as $clientId) {
            foreach (lookup($this->api, '/api/v3/core/applications/?slug=' . $clientId) as $application) {
                $this->api->delete(sprintf('/api/v3/core/applications/%s/', is_array($application) ? text($application, 'slug') : '?'));
            }
            foreach (lookup($this->api, '/api/v3/providers/oauth2/?name=' . $clientId) as $provider) {
                $this->api->delete(sprintf('/api/v3/providers/oauth2/%s/', is_array($provider) ? (string) field($provider, 'pk') : '?'));
            }
        }
    }

    /**
     * @return array<mixed> the token response
     */
    private function codeFlow(string $clientId, string $secret, string $tokenBase): array
    {
        return codeFlow($this->base . '/application/o/authorize/', $tokenBase . '/application/o/token/', $clientId, $secret, $this->signIn(...));
    }

    private function browser(): Client
    {
        return $this->browser ?? throw new LogicException('nobody signed in yet');
    }

    private function restoreValidity(): void
    {
        if ($this->validity !== null) {
            $this->patchProvider(['access_token_validity' => $this->validity]);
            $this->validity = null;
        }
    }

    /**
     * @param array<string, string> $changes
     */
    private function patchProvider(array $changes): void
    {
        $provider = one($this->api, '/api/v3/providers/oauth2/?client_id=' . rawurlencode(env('OIDC_CLIENT_ID')));
        $answer = jsonRequest('PATCH', sprintf('%s/api/v3/providers/oauth2/%s/', $this->base, (string) field($provider, 'pk')), $changes, ['Authorization: Bearer ' . env('AUTHENTIK_TOKEN')]);
        expect($answer['status'] === 200, sprintf('changing the provider of %s at authentik answered %d: %s', env('OIDC_CLIENT_ID'), $answer['status'], json_encode($answer['body'])));
    }
}

/**
 * Ory Hydra, from tests/conformance/compose.yaml. It has no login or consent pages: the check accepts both
 * through the admin API, with the subject and the claims of alice, which carry no email_verified but for the token of
 * the sign-up.
 */
final class HydraProvider implements Provider
{
    private const array CLAIMS = [
        'sub' => 'alice',
        'oid' => 'conformance|alice',
        'preferred_username' => 'alice',
        'email' => 'alice@example.com',
    ];
    private const string EXPIRING_CLIENT = 'conformance-expiring';
    private const string SERVICE_CLIENT = 'garden-manager-audit';
    private const string OTHER_AUDIENCE = 'conformance-other-api';

    private readonly string $admin;

    /** @var array{groups?: list<string>} */
    private array $groups = [];
    private ?Client $browser = null;

    public function __construct()
    {
        $this->admin = env('HYDRA_ADMIN_URL');
    }

    /**
     * @return array<string, mixed> the client of web
     */
    private static function webClient(): array
    {
        return [
            'client_secret' => env('WEB_OIDC_CLIENT_SECRET'),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'scope' => SCOPE,
            'redirect_uris' => [env('APP_URL') . '/oidc/callback'],
            'post_logout_redirect_uris' => [env('APP_URL') . '/signed-out'],
            'token_endpoint_auth_method' => 'client_secret_basic',
        ];
    }

    public function prepare(): void
    {
        $client = self::webClient();
        $this->putClient(env('OIDC_CLIENT_ID'), $client);
        $this->putClient(self::EXPIRING_CLIENT, $client);
        $this->putClient(self::SERVICE_CLIENT, [
            'client_secret' => env('AUDIT_SERVICE_CLIENT_SECRET'),
            'grant_types' => ['client_credentials'],
            'response_types' => [],
            'scope' => '',
            'token_endpoint_auth_method' => 'client_secret_basic',
            'access_token_strategy' => 'jwt',
            'audience' => [env('OIDC_CLIENT_ID'), self::OTHER_AUDIENCE],
        ]);
        $lifespans = jsonRequest('PUT', sprintf('%s/admin/clients/%s/lifespans', $this->admin, self::EXPIRING_CLIENT), ['authorization_code_grant_access_token_lifespan' => '8s']);
        expect($lifespans['status'] === 200, sprintf('setting the token lifespans of %s answered %d', self::EXPIRING_CLIENT, $lifespans['status']));
    }

    public function signIn(string $authorizationRequest): string
    {
        return $this->authorize($authorizationRequest, [...self::CLAIMS, ...$this->groups]);
    }

    public function asksForLogin(string $authorizationRequest): bool
    {
        $login = $this->challenge($this->browser(), $authorizationRequest, 'login_challenge');
        $request = jsonRequest('GET', sprintf('%s/admin/oauth2/auth/requests/login?login_challenge=%s', $this->admin, rawurlencode($login)));
        expect($request['status'] === 200 && is_bool($request['body']['skip'] ?? null), sprintf('the login request answered %d: %s', $request['status'], json_encode($request['body'])));

        return !$request['body']['skip'];
    }

    public function endSession(string $endSessionRequest): string
    {
        $next = $this->accept('logout', $this->challenge($this->browser(), $endSessionRequest, 'logout_challenge'));

        return $this->browser()->request('GET', $next, follow: false)['location'] ?? 'no redirect';
    }

    public function signInAgain(string $authorizationRequest): string
    {
        return $this->authorize($authorizationRequest, self::CLAIMS, $this->browser());
    }

    public function backChannelClient(string $logoutUri): string
    {
        $secret = base64url(random_bytes(32));
        $this->putClient(BACK_CHANNEL_CLIENT, [
            'client_secret' => $secret,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'scope' => SCOPE,
            'redirect_uris' => [env('APP_URL') . '/oidc/callback'],
            'token_endpoint_auth_method' => 'client_secret_basic',
            'backchannel_logout_uri' => $logoutUri,
            'backchannel_logout_session_required' => true,
        ]);

        return $secret;
    }

    public function redirectLogoutsOfWeb(string $logoutUri): void
    {
        $this->putClient(env('OIDC_CLIENT_ID'), [...self::webClient(), 'backchannel_logout_uri' => $logoutUri, 'backchannel_logout_session_required' => true]);
    }

    public function endSessionAsAdmin(string $sid): void
    {
        $this->endSessions(['sid' => $sid]);
    }

    /**
     * Ends every session of alice at once.
     */
    public function endSessionsOfSubject(): void
    {
        $this->endSessions(['subject' => self::CLAIMS['sub']]);
    }

    /**
     * @param array<string, string> $which
     */
    private function endSessions(array $which): void
    {
        $answer = jsonRequest('DELETE', $this->admin . '/admin/oauth2/auth/sessions/login?' . http_build_query($which));
        expect($answer['status'] === 204, sprintf('ending the sessions at hydra answered %d: %s', $answer['status'], json_encode($answer['body'])));
    }

    public function subject(): string
    {
        return self::CLAIMS[env('OIDC_SUBJECT_CLAIM')] ?? throw new RuntimeException(sprintf('the check gives alice no claim %s', env('OIDC_SUBJECT_CLAIM')));
    }

    public function displayName(): string
    {
        return self::CLAIMS['preferred_username'];
    }

    public function email(): string
    {
        return self::CLAIMS['email'];
    }

    public function expiringToken(): IssuedToken
    {
        $discovery = discovery();
        $tokens = codeFlow(text($discovery, 'authorization_endpoint'), text($discovery, 'token_endpoint'), self::EXPIRING_CLIENT, env('WEB_OIDC_CLIENT_SECRET'), $this->signIn(...));
        $lifetime = field($tokens, 'expires_in');
        expect(is_int($lifetime) && $lifetime <= 8, sprintf('the token of %s lives %s s', self::EXPIRING_CLIENT, var_export($lifetime, true)));

        return new IssuedToken(text($tokens, 'access_token'), time() + $lifetime);
    }

    public function tokenWithVerifiedEmail(): string
    {
        $discovery = discovery();
        $verified = fn(string $authorizationRequest): string => $this->authorize($authorizationRequest, [...self::CLAIMS, 'email_verified' => true]);

        return text(codeFlow(text($discovery, 'authorization_endpoint'), text($discovery, 'token_endpoint'), env('OIDC_CLIENT_ID'), env('WEB_OIDC_CLIENT_SECRET'), $verified), 'access_token');
    }

    public function tokenOfAnotherIssuer(): null
    {
        return null;
    }

    public function tokenOfAnotherClient(): null
    {
        return null;
    }

    public function serviceClient(): ServiceCredentials
    {
        // Hydra leaves aud empty unless the client asks for one.
        return new ServiceCredentials(self::SERVICE_CLIENT, env('AUDIT_SERVICE_CLIENT_SECRET'), env('OIDC_CLIENT_ID'));
    }

    public function serviceClientOfAnotherAudience(): ServiceCredentials
    {
        return new ServiceCredentials(self::SERVICE_CLIENT, env('AUDIT_SERVICE_CLIENT_SECRET'), self::OTHER_AUDIENCE);
    }

    public function claimGroup(bool $held): void
    {
        $this->groups = $held ? ['groups' => ['another-group', GROUP_VALUE]] : [];
    }

    public function cleanUp(): void {}

    /**
     * Signs alice in with $claims for the authorization request, in a new browser unless one is given, and returns the
     * callback hydra answers with: the login with the subject of the claim sub, the consent with the others in the
     * session.
     *
     * @param array<string, mixed> $claims
     */
    private function authorize(string $authorizationRequest, array $claims, ?Client $browser = null): string
    {
        $this->browser = $browser ??= new Client('');
        $login = $this->challenge($browser, $authorizationRequest, 'login_challenge');
        $next = $this->accept('login', $login, ['subject' => $claims['sub'], 'remember' => true]);
        $consent = $this->challenge($browser, $next, 'consent_challenge');
        $request = jsonRequest('GET', sprintf('%s/admin/oauth2/auth/requests/consent?consent_challenge=%s', $this->admin, rawurlencode($consent)));
        expect($request['status'] === 200, sprintf('the consent request answered %d', $request['status']));
        $next = $this->accept('consent', $consent, [
            'grant_scope' => $request['body']['requested_scope'] ?? [],
            'session' => ['id_token' => array_diff_key($claims, ['sub' => true])],
        ]);

        return $browser->request('GET', $next, follow: false)['location'] ?? 'no redirect';
    }

    private function browser(): Client
    {
        return $this->browser ?? throw new LogicException('nobody signed in yet');
    }

    /**
     * Creates the client, or replaces it when it exists.
     *
     * @param array<string, mixed> $client
     */
    private function putClient(string $id, array $client): void
    {
        $existing = jsonRequest('GET', sprintf('%s/admin/clients/%s', $this->admin, rawurlencode($id)));
        $answer = $existing['status'] === 404
            ? jsonRequest('POST', $this->admin . '/admin/clients', ['client_id' => $id, ...$client])
            : jsonRequest('PUT', sprintf('%s/admin/clients/%s', $this->admin, rawurlencode($id)), ['client_id' => $id, ...$client]);
        expect(in_array($answer['status'], [200, 201], true), sprintf('storing the client %s at hydra answered %d: %s', $id, $answer['status'], json_encode($answer['body'])));
    }

    /**
     * Follows $url to the login or consent page and returns the challenge it names.
     */
    private function challenge(Client $browser, string $url, string $parameter): string
    {
        $location = $browser->request('GET', $url, follow: false)['location'] ?? '';
        $challenge = query($location)[$parameter] ?? null;
        expect(is_string($challenge) && $challenge !== '', sprintf('hydra answered %s with %s, not with a %s', $url, $location, $parameter));

        return $challenge;
    }

    /**
     * Accepts a login, consent or logout request and returns where hydra continues.
     *
     * @param array<string, mixed> $decision
     */
    private function accept(string $flow, string $challenge, ?array $decision = null): string
    {
        $answer = jsonRequest('PUT', sprintf('%s/admin/oauth2/auth/requests/%s/accept?%s_challenge=%s', $this->admin, $flow, $flow, rawurlencode($challenge)), $decision);
        $next = $answer['body']['redirect_to'] ?? null;
        expect($answer['status'] === 200 && is_string($next), sprintf('accepting the %s request answered %d: %s', $flow, $answer['status'], json_encode($answer['body'])));

        return $next;
    }
}

function provider(string $profile): Provider
{
    return match ($profile) {
        'authentik' => new AuthentikProvider(),
        'hydra' => new HydraProvider(),
        default => throw new RuntimeException(sprintf('no provider for the profile %s', $profile)),
    };
}

/**
 * The discovery document at OIDC_DISCOVERY_URL.
 *
 * @return array<mixed>
 */
function discovery(): array
{
    static $documents = [];

    return $documents[env('OIDC_DISCOVERY_URL')] ??= new Client('')->get(env('OIDC_DISCOVERY_URL'));
}
