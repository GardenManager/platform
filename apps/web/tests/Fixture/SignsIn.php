<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * The login of a kernel test through oidc_login against StubOidcProvider, for a WebTestCase.
 */
trait SignsIn
{
    private const string APP = 'https://app.gm.localtest.me';

    /**
     * Requests the landing page, completes the login at the stub and follows the redirect back. The user has no
     * last-used tenant since StubOidcProvider::start(), so the login lands on the landing page.
     */
    private static function signIn(KernelBrowser $browser): void
    {
        $browser->request('GET', self::APP . '/');
        self::returnFromProvider($browser, self::authorizationRequest($browser->getResponse()));
        self::assertResponseRedirects(self::APP . '/');
        $browser->followRedirect();
    }

    /**
     * Answers an authorization request as the provider does after the user signed in.
     *
     * @param array<string, string> $query
     */
    private static function returnFromProvider(KernelBrowser $browser, array $query): void
    {
        StubOidcProvider::expectNonce($query['nonce'] ?? '');
        $browser->request('GET', self::APP . '/oidc/callback?' . http_build_query(['code' => 'the-code', 'state' => $query['state'] ?? '']));
    }

    /**
     * Asserts a redirect to the authorization endpoint of the stub and returns its query.
     *
     * @return array<string, string>
     */
    private static function authorizationRequest(Response $response): array
    {
        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        $location = (string) $response->headers->get('Location');
        self::assertStringStartsWith(StubOidcProvider::AUTHORIZE . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $fields = [];
        foreach ($query as $name => $value) {
            if (is_string($value)) {
                $fields[(string) $name] = $value;
            }
        }

        return $fields;
    }
}
