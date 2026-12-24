<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Testing;

use GardenManager\PHPStan\WorkerState;
use LogicException;
use OpenSSLAsymmetricKey;
use SensitiveParameter;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Http\Oidc\OidcLogoutToken;

/**
 * An OIDC provider for the tests of a service API, as the mock response factory of the HTTP client: discovery, JWKS
 * and userinfo, with the issuer at the host and the discovery document under an application path. accessToken()
 * signs a JWS access token with an RS256 key made once per process; the userinfo endpoint answers the claims of such
 * a token until it expires.
 */
#[WorkerState(reason: 'The test provider reuses its signing keys across requests.')]
final class StubOidcProvider
{
    public const string ISSUER = 'https://oidc.test/';
    public const string DISCOVERY_URL = 'https://oidc.test/application/o/web/.well-known/openid-configuration';
    public const string JWKS_URL = 'https://oidc.test/application/o/web/jwks/';
    public const string USERINFO_URL = 'https://oidc.test/application/o/userinfo/';
    public const string CLIENT_ID = 'web';
    private const string KEY_ID = 'stub-key';

    private static ?OpenSSLAsymmetricKey $key = null;
    private static ?OpenSSLAsymmetricKey $otherKey = null;

    /**
     * An access token of CLIENT_ID for $subject, valid for five minutes, with $claims added; a null claim is left out.
     *
     * @param array<string, mixed> $claims
     */
    public static function accessToken(string $subject, array $claims = []): string
    {
        return self::sign(self::claims($subject, $claims), self::key());
    }

    /**
     * The logout token of a back-channel logout of $subject; not every provider gives it a type of its own.
     */
    public static function logoutToken(string $subject, string $type = 'logout+jwt', bool $withEvent = true): string
    {
        return self::sign(self::claims($subject, [
            'azp' => null,
            'scope' => null,
            'jti' => 'the-logout',
            'sid' => 'the-session',
            'events' => $withEvent ? [OidcLogoutToken::EVENT => (object) []] : null,
        ]), self::key(), $type);
    }

    /**
     * The same token as accessToken(), signed with a key that the JWKS does not publish.
     *
     * @param array<string, mixed> $claims
     */
    public static function accessTokenOfAnotherKey(string $subject, array $claims = []): string
    {
        self::$otherKey ??= self::newKey();

        return self::sign(self::claims($subject, $claims), self::$otherKey);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        return match ($url) {
            self::DISCOVERY_URL => self::json([
                'issuer' => self::ISSUER,
                'jwks_uri' => self::JWKS_URL,
                'userinfo_endpoint' => self::USERINFO_URL,
                'response_types_supported' => ['code'],
                'subject_types_supported' => ['public'],
                'id_token_signing_alg_values_supported' => ['RS256'],
            ]),
            self::JWKS_URL => self::json(['keys' => [self::jwk()]]),
            self::USERINFO_URL => self::userinfo($options),
            default => new MockResponse('', ['http_code' => 404]),
        };
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @return array<string, mixed>
     */
    private static function claims(string $subject, array $claims): array
    {
        $now = time();
        $all = [
            'iss' => self::ISSUER,
            'sub' => $subject,
            'aud' => self::CLIENT_ID,
            'azp' => self::CLIENT_ID,
            'iat' => $now,
            'exp' => $now + 300,
            'scope' => 'openid profile email',
            ...$claims,
        ];

        return array_filter($all, static fn(mixed $value): bool => null !== $value);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function userinfo(array $options): MockResponse
    {
        $headers = $options['normalized_headers'] ?? [];
        $values = is_array($headers) ? $headers['authorization'] ?? [] : [];
        $header = is_array($values) ? $values[0] ?? '' : '';
        $claims = 1 === preg_match('/^authorization:\s*Bearer\s+(\S+)$/i', is_string($header) ? $header : '', $match)
            ? self::verifiedClaims($match[1])
            : null;
        $expires = $claims['exp'] ?? null;
        if (null === $claims || !is_int($expires) || $expires < time()) {
            return new MockResponse('', ['http_code' => 401]);
        }
        unset($claims['iss'], $claims['aud'], $claims['azp'], $claims['iat'], $claims['exp'], $claims['scope']);

        return self::json($claims);
    }

    /**
     * @return array<string, mixed>|null the claims of a token this provider signed
     */
    private static function verifiedClaims(#[SensitiveParameter] string $token): ?array
    {
        $parts = explode('.', $token);
        if (3 !== count($parts)) {
            return null;
        }
        $details = openssl_pkey_get_details(self::key());
        $public = is_array($details) ? $details['key'] ?? null : null;
        $signature = self::base64urlDecode($parts[2]);
        if (!is_string($public) || false === $signature
            || 1 !== openssl_verify($parts[0] . '.' . $parts[1], $signature, $public, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $payload = self::base64urlDecode($parts[1]);
        $claims = false === $payload ? null : json_decode($payload, true);
        if (!is_array($claims)) {
            return null;
        }
        $named = [];
        foreach ($claims as $name => $value) {
            $named[(string) $name] = $value;
        }

        return $named;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function sign(array $claims, OpenSSLAsymmetricKey $key, string $type = 'JWT'): string
    {
        $input = self::base64url(self::encode(['alg' => 'RS256', 'kid' => self::KEY_ID, 'typ' => $type]))
            . '.' . self::base64url(self::encode($claims));
        if (!openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256) || !is_string($signature)) {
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
        return self::$key ??= self::newKey();
    }

    private static function newKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);

        return false === $key ? throw new LogicException('openssl_pkey_new() failed.') : $key;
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

    private static function base64urlDecode(string $text): string|false
    {
        return base64_decode(str_pad(strtr($text, '-_', '+/'), (int) (ceil(strlen($text) / 4) * 4), '='), true);
    }
}
