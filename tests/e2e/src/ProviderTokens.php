<?php

declare(strict_types=1);

namespace GardenManager\E2e;

use Playwright\Page\PageInterface;

/**
 * Access tokens of the OIDC client web for a user who is signed in at the provider, through the authorization code flow
 * with PKCE, for the calls of an API that web has no screen for. The runner sends the authorization request itself with
 * the cookies of the browser, so the callback never reaches web.
 */
final class ProviderTokens
{
    private const string CALLBACK = '/oidc/callback';

    public static function accessToken(PageInterface $page): string
    {
        $discovery = Http::json('GET', Environment::get('OIDC_DISCOVERY_URL'));
        $authorize = $discovery['authorization_endpoint'] ?? null;
        $exchange = $discovery['token_endpoint'] ?? null;
        if (!is_string($authorize) || !is_string($exchange) || '' === $exchange) {
            throw new \RuntimeException('the discovery document names no authorization or token endpoint');
        }
        $verifier = self::random();
        $state = self::random();
        $callback = Http::redirect($authorize . '?' . http_build_query([
            'client_id' => Environment::get('OIDC_CLIENT_ID'),
            'response_type' => 'code',
            'redirect_uri' => Environment::app(self::CALLBACK),
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => self::base64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]), ['Cookie: ' . self::cookies($page, $authorize)]);
        parse_str((string) parse_url($callback, PHP_URL_QUERY), $answer);
        if (($answer['state'] ?? null) !== $state || !is_string($answer['code'] ?? null)) {
            throw new \RuntimeException('the provider answered the authorization request without a code');
        }

        $tokens = Http::json('POST', $exchange, [
            'Content-Type: application/x-www-form-urlencoded',
            'Authorization: Basic ' . base64_encode(Environment::get('OIDC_CLIENT_ID') . ':' . Environment::get('OIDC_CLIENT_SECRET')),
        ], http_build_query(['grant_type' => 'authorization_code', 'code' => $answer['code'], 'redirect_uri' => Environment::app(self::CALLBACK), 'code_verifier' => $verifier]));

        return is_string($tokens['access_token'] ?? null) ? $tokens['access_token'] : throw new \RuntimeException('the provider issued no access token');
    }

    private static function cookies(PageInterface $page, string $url): string
    {
        $cookies = [];
        foreach ($page->context()->cookies([$url]) as $cookie) {
            $cookies[] = $cookie['name'] . '=' . $cookie['value'];
        }

        return implode('; ', $cookies);
    }

    private static function random(): string
    {
        return self::base64url(random_bytes(32));
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
