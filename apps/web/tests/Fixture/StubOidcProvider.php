<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use Closure;
use LogicException;
use OpenSSLAsymmetricKey;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Http\Oidc\OidcLogoutToken;

use function Symfony\Component\Clock\now;

/**
 * The OIDC provider of the kernel tests, as the mock response factory of the HTTP client: discovery, JWKS, token and
 * userinfo endpoints at https://oidc.test. It signs ID tokens with a key made once per process, for the subject and
 * name that start() sets and the nonce that the test hands over with expectNonce(). It rotates the refresh token at
 * every refresh and refuses one that was used before; which were used is in Valkey, so that the processes of a test
 * share it.
 */
final class StubOidcProvider
{
    public const string ISSUER = 'https://oidc.test/';
    public const string DISCOVERY = 'https://oidc.test/application/o/web/.well-known/openid-configuration';
    public const string AUTHORIZE = 'https://oidc.test/authorize';
    public const string TOKEN = 'https://oidc.test/token';
    public const string USERINFO = 'https://oidc.test/userinfo';
    public const string JWKS = 'https://oidc.test/jwks';
    public const string END_SESSION = 'https://oidc.test/end-session';
    public const string REVOCATION = 'https://oidc.test/revoke';
    public const string CLIENT_ID = 'web';
    public const string CLIENT_SECRET = 'web-test-client-secret';
    private const string KEY_ID = 'stub-key';
    private const string USED_PREFIX = 'web-test:oidc:used:';
    private const string GRANTS_PREFIX = 'web-test:oidc:grants:';

    private static ?OpenSSLAsymmetricKey $key = null;
    private static string $subject = '';
    private static string $name = '';
    private static string $nonce = '';
    private static string $sid = '';
    private static int $latency = 0;
    private static string $tokenEndpoint = self::TOKEN;

    /** @var array<string, string> the endpoints that not every provider announces */
    private static array $optionalEndpoints = [];

    /** @var list<array<string, string>> the forms of the revocation requests, with their authorization header */
    private static array $revocations = [];

    /** @var (Closure(array<string, string>): ?MockResponse)|null */
    private static ?Closure $refreshAnswer = null;

    /** @var array<string, MockResponse> by URL */
    private static array $answers = [];

    /** @var list<array<string, string>> the forms of the token requests */
    private static array $tokenRequests = [];

    /** @var list<string> the authorization headers of the token requests */
    private static array $tokenAuthorizations = [];

    /** @var list<array{access_token: string, id_token: string, refresh_token: string}> */
    private static array $issued = [];

    /**
     * Forgets earlier logins and signs the next ones in as this user. A login of web enters the last-used tenant,
     * which outlives a login in Valkey, so start() forgets that of every user too.
     */
    public static function start(string $subject, string $name): void
    {
        Valkey::forgetLastUsedTenants();
        Valkey::connect()->del(self::GRANTS_PREFIX . 'accepted:' . $subject, self::GRANTS_PREFIX . 'refused:' . $subject);
        self::join($subject, $name);
    }

    /**
     * Answers for the user that another process started, and keeps what Valkey knows of the refreshes. Each refresh
     * takes $latency microseconds.
     */
    public static function join(string $subject, string $name, int $latency = 0): void
    {
        self::$subject = $subject;
        self::$name = $name;
        self::$latency = $latency;
        self::$refreshAnswer = null;
        self::$answers = [];
        self::$tokenEndpoint = self::TOKEN;
        self::$optionalEndpoints = ['end_session_endpoint' => self::END_SESSION, 'revocation_endpoint' => self::REVOCATION];
        self::$revocations = [];
        self::$nonce = '';
        self::$sid = bin2hex(random_bytes(16));
        self::$tokenRequests = [];
        self::$tokenAuthorizations = [];
        self::$issued = [];
    }

    /**
     * Answers every later refresh with what $answer returns for the form of the request; null rotates the token as usual.
     *
     * @param Closure(array<string, string>): ?MockResponse $answer
     */
    public static function answerRefresh(Closure $answer): void
    {
        self::$refreshAnswer = $answer;
    }

    /**
     * Answers every later request to $url with $response.
     */
    public static function answer(string $url, MockResponse $response): void
    {
        self::$answers[$url] = $response;
    }

    /**
     * Announces the token endpoint in another spelling of its URL.
     */
    public static function announceTokenEndpoint(string $url): void
    {
        self::$tokenEndpoint = $url;
    }

    /**
     * Announces another end-session or revocation endpoint, or none for null.
     */
    public static function announce(string $endpoint, ?string $url): void
    {
        unset(self::$optionalEndpoints[$endpoint]);
        if (null !== $url) {
            self::$optionalEndpoints[$endpoint] = $url;
        }
    }

    /**
     * @return list<array<string, string>> the forms of the revocation requests, with their authorization header
     */
    public static function revocations(): array
    {
        return self::$revocations;
    }

    /**
     * How many refreshes of the user every process got tokens for since start().
     */
    public static function acceptedRefreshes(): int
    {
        return Valkey::count(self::GRANTS_PREFIX . 'accepted:' . self::$subject);
    }

    /**
     * How many refreshes of the user used a refresh token again since start().
     */
    public static function reusedRefreshTokens(): int
    {
        return Valkey::count(self::GRANTS_PREFIX . 'refused:' . self::$subject);
    }

    /**
     * The nonce of the authorization request whose callback comes next.
     */
    public static function expectNonce(string $nonce): void
    {
        self::$nonce = $nonce;
    }

    /**
     * @return array<string, string>
     */
    public static function lastTokenRequest(): array
    {
        $form = end(self::$tokenRequests);

        return false === $form ? throw new LogicException('No token request yet.') : $form;
    }

    public static function lastTokenAuthorization(): string
    {
        $authorization = end(self::$tokenAuthorizations);

        return false === $authorization ? throw new LogicException('No token request yet.') : $authorization;
    }

    /**
     * Every token issued since start().
     *
     * @return list<string>
     */
    public static function issuedTokens(): array
    {
        return array_merge(...array_map(array_values(...), self::$issued));
    }

    /**
     * @return array{access_token: string, id_token: string, refresh_token: string}
     */
    public static function lastIssued(): array
    {
        $issued = end(self::$issued);

        return false === $issued ? throw new LogicException('No tokens issued yet.') : $issued;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        return self::$answers[$url] ?? match ($url) {
            self::DISCOVERY => self::json([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::AUTHORIZE,
                'token_endpoint' => self::$tokenEndpoint,
                'userinfo_endpoint' => self::USERINFO,
                'jwks_uri' => self::JWKS,
                'response_types_supported' => ['code'],
                'subject_types_supported' => ['public'],
                'id_token_signing_alg_values_supported' => ['RS256'],
                'code_challenge_methods_supported' => ['S256'],
                'token_endpoint_auth_methods_supported' => ['client_secret_basic'],
                ...self::$optionalEndpoints,
            ]),
            self::JWKS => self::json(['keys' => [self::jwk()]]),
            self::TOKEN => self::token($options),
            self::USERINFO => self::userinfo($options),
            self::REVOCATION => self::revoke($options),
            default => new MockResponse('', ['http_code' => 404]),
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function token(array $options): MockResponse
    {
        $fields = self::form($options);
        self::$tokenRequests[] = $fields;
        self::$tokenAuthorizations[] = self::header($options, 'authorization');

        $refresh = 'refresh_token' === ($fields['grant_type'] ?? null);
        if ($refresh) {
            usleep(self::$latency);
            $answer = null === self::$refreshAnswer ? null : (self::$refreshAnswer)($fields);
            if (null !== $answer) {
                return $answer;
            }
            $redis = Valkey::connect();
            if (true !== $redis->set(self::USED_PREFIX . hash('sha256', $fields['refresh_token'] ?? ''), '1', ['NX', 'EX' => 600])) {
                $redis->incr(self::GRANTS_PREFIX . 'refused:' . self::$subject);

                return self::refusal('invalid_grant');
            }
            $redis->incr(self::GRANTS_PREFIX . 'accepted:' . self::$subject);
        }

        $now = now()->getTimestamp();
        $issued = [
            'access_token' => 'stub-access-' . bin2hex(random_bytes(16)),
            'id_token' => self::sign([
                'iss' => self::ISSUER,
                'sub' => self::$subject,
                'aud' => self::CLIENT_ID,
                'iat' => $now,
                'exp' => $now + 300,
                'auth_time' => $now,
                'sid' => self::$sid,
                ...$refresh ? [] : ['nonce' => self::$nonce],
            ]),
            'refresh_token' => 'stub-refresh-' . bin2hex(random_bytes(16)),
        ];
        self::$issued[] = $issued;

        return self::json([...$issued, 'token_type' => 'Bearer', 'expires_in' => 300, 'scope' => 'openid profile email offline_access']);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function revoke(array $options): MockResponse
    {
        self::$revocations[] = [...self::form($options), 'authorization' => self::header($options, 'authorization')];

        return new MockResponse('');
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, string>
     */
    private static function form(array $options): array
    {
        $body = $options['body'] ?? '';
        parse_str(is_string($body) ? $body : '', $form);
        $fields = [];
        foreach ($form as $field => $value) {
            if (is_string($value)) {
                $fields[(string) $field] = $value;
            }
        }

        return $fields;
    }

    /**
     * An error of the token endpoint, RFC 6749, section 5.2.
     */
    public static function refusal(string $error, int $status = 400): MockResponse
    {
        return new MockResponse(self::encode(['error' => $error]), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/json']]);
    }

    /**
     * An ID token of the user as a refresh returns it, with $claims in place of its own.
     *
     * @param array<string, mixed> $claims
     */
    public static function idToken(array $claims = []): string
    {
        $now = now()->getTimestamp();

        return self::sign([...['iss' => self::ISSUER, 'sub' => self::$subject, 'aud' => self::CLIENT_ID, 'iat' => $now, 'exp' => $now + 300], ...$claims]);
    }

    /**
     * The token that the provider posts when the session of the user there ends, with $claims in place of its own; null
     * leaves a claim out.
     *
     * @param array<string, mixed> $claims
     */
    public static function logoutToken(array $claims = []): string
    {
        $now = now()->getTimestamp();

        return self::sign(array_filter([
            'iss' => self::ISSUER,
            'sub' => self::$subject,
            'aud' => self::CLIENT_ID,
            'iat' => $now,
            'exp' => $now + 300,
            'jti' => bin2hex(random_bytes(16)),
            'sid' => self::$sid,
            'events' => [OidcLogoutToken::EVENT => (object) []],
            ...$claims,
        ], static fn(mixed $claim): bool => null !== $claim), 'logout+jwt');
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function userinfo(array $options): MockResponse
    {
        $issued = end(self::$issued);
        if (false === $issued || self::header($options, 'authorization') !== 'Bearer ' . $issued['access_token']) {
            return new MockResponse('', ['http_code' => 401]);
        }

        return self::json([
            'sub' => self::$subject,
            'name' => self::$name,
            'preferred_username' => 'stub-user',
            'email' => 'stub-user@example.com',
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function header(array $options, string $name): string
    {
        $headers = $options['normalized_headers'] ?? [];
        $values = is_array($headers) ? $headers[$name] ?? [] : [];
        $value = is_array($values) ? $values[0] ?? '' : '';

        return is_string($value) ? (string) preg_replace('/^[^:]+:\s*/', '', $value) : '';
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function sign(array $claims, string $type = 'JWT'): string
    {
        $input = self::base64url(self::encode(['alg' => 'RS256', 'kid' => self::KEY_ID, 'typ' => $type]))
            . '.' . self::base64url(self::encode($claims));
        if (!openssl_sign($input, $signature, self::key(), OPENSSL_ALGO_SHA256) || !is_string($signature)) {
            throw new LogicException('openssl_sign() failed.');
        }

        return $input . '.' . self::base64url($signature);
    }

    /**
     * @return array<string, string>
     */
    private static function jwk(): array
    {
        $details = openssl_pkey_get_details(self::key());
        $rsa = is_array($details) ? $details['rsa'] ?? null : null;
        if (!is_array($rsa) || !is_string($rsa['n'] ?? null) || !is_string($rsa['e'] ?? null)) {
            throw new LogicException('The stub key is not an RSA key.');
        }

        return ['kty' => 'RSA', 'kid' => self::KEY_ID, 'use' => 'sig', 'alg' => 'RS256', 'n' => self::base64url($rsa['n']), 'e' => self::base64url($rsa['e'])];
    }

    private static function key(): OpenSSLAsymmetricKey
    {
        if (null === self::$key) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            self::$key = false === $key ? throw new LogicException('openssl_pkey_new() failed.') : $key;
        }

        return self::$key;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): MockResponse
    {
        return new MockResponse(self::encode($data), ['response_headers' => ['Content-Type' => 'application/json']]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
