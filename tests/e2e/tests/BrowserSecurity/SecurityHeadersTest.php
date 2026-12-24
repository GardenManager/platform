<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\BrowserSecurity;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Http;
use GardenManager\E2e\ProviderTokens;
use GardenManager\E2e\TestUser;

/**
 * The security headers and the session cookie as they leave the edge, of web and of one service API.
 */
final class SecurityHeadersTest extends BrowserTestCase
{
    private const array WEB = [
        'strict-transport-security' => 'max-age=31536000',
        'x-content-type-options' => 'nosniff',
        'x-frame-options' => 'DENY',
        'referrer-policy' => 'same-origin',
    ];

    public function testEveryAnswerOfWebHasTheSecurityHeaders(): void
    {
        foreach (['/_components' => 200, '/' => 302, '/login/failed' => 200, '/health/live' => 200] as $path => $status) {
            $answer = Http::answer('GET', Environment::app($path));

            self::assertSame($status, $answer['status'], $path);
            foreach (self::WEB as $name => $value) {
                self::assertSame([$value], $answer['headers'][$name] ?? null, sprintf('%s of %s', $name, $path));
            }
            self::assertStringContainsString('geolocation=()', $answer['headers']['permissions-policy'][0] ?? '', $path);
        }
    }

    public function testThePolicyAllowsTheProviderForFormsOnlyAndItsNonceChangesWithEachRequest(): void
    {
        $nonces = [];
        for ($request = 0; $request < 8; ++$request) {
            $policy = Http::answer('GET', Environment::app('/login/failed'))['headers']['content-security-policy'] ?? [];
            self::assertCount(1, $policy);
            self::assertSame(1, preg_match("/script-src 'self' 'nonce-([^']+)';/", $policy[0], $match), $policy[0]);
            self::assertStringContainsString(sprintf("form-action 'self' %s;", rtrim(Environment::provider(), '/')), $policy[0]);
            self::assertStringContainsString("frame-ancestors 'none'", $policy[0]);
            self::assertStringNotContainsString('unsafe', $policy[0]);
            $nonces[] = $match[1];
        }

        self::assertSame($nonces, array_values(array_unique($nonces)));
    }

    public function testTheSessionCookieIsOfThisHostAndOutOfReachOfScripts(): void
    {
        $cookies = $this->newPage(TestUser::Alice)->context()->cookies([Environment::app()]);
        $session = array_find($cookies, static fn(array $cookie): bool => '__Host-gm_session' === $cookie['name']) ?? [];

        unset($session['value']);
        self::assertEquals([
            'name' => '__Host-gm_session',
            // A cookie of the host alone has no leading dot.
            'domain' => parse_url(Environment::app(), PHP_URL_HOST),
            'path' => '/',
            'secure' => true,
            'httpOnly' => true,
            'sameSite' => 'Lax',
            'expires' => -1,
        ], $session);
    }

    public function testAnAnswerOfAServiceApiIsNeitherSniffedNorStored(): void
    {
        $url = rtrim(Environment::get('IDENTITY_API_URL'), '/') . '/v1/me';
        $token = ProviderTokens::accessToken($this->newPage(TestUser::Alice));

        foreach ([[200, ['Authorization: Bearer ' . $token]], [401, []]] as [$status, $headers]) {
            $answer = Http::answer('GET', $url, $headers);

            self::assertSame($status, $answer['status']);
            self::assertSame(['nosniff'], $answer['headers']['x-content-type-options'] ?? null);
            self::assertSame(['no-store, private'], $answer['headers']['cache-control'] ?? null);
        }
    }
}
