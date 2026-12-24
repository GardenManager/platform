<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Authentication\Infrastructure\Security\RestartLoginOnRefusedToken;
use GardenManager\Web\Authentication\Infrastructure\Security\StartSessionOnLogin;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\SessionAccessTokenSource;
use GardenManager\Web\Identity\Infrastructure\Http\HttpIdentityApi;
use GardenManager\Web\Tests\Fixture\ExpiresTokens;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What web logs, at every level, while users sign in and see the landing page, their tokens are refreshed or not and
 * the calls to identity fail.
 */
#[CoversClass(HttpIdentityApi::class)]
#[CoversClass(SessionAccessTokenSource::class)]
#[CoversClass(StartSessionOnLogin::class)]
#[CoversClass(RestartLoginOnRefusedToken::class)]
final class NoTokenInLogsTest extends WebTestCase
{
    use ExpiresTokens;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    public function testNoTokenIsWrittenToTheLogAtAnyLevel(): void
    {
        $browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        CapturedLog::clear();

        self::signIn($browser);
        $browser->request('GET', self::APP . '/');
        foreach ($this->failures() as $failure) {
            StubIdentityApi::answer('GET', StubIdentityApi::ME, $failure);
            $browser->request('GET', self::APP . '/');
        }
        foreach ([null, 503, 400] as $status) {
            StubOidcProvider::answerRefresh(static fn(array $form): ?MockResponse => null === $status ? null : new MockResponse(
                json_encode(['error' => 'invalid_request', 'title' => 'Refused', 'detail' => $form['refresh_token'] ?? ''], JSON_THROW_ON_ERROR),
                ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/json']],
            ));
            self::expireAccessToken($browser->getRequest()->getSession()->getId());
            $browser->request('GET', self::APP . '/');
        }
        self::assertCount(1, array_filter(CapturedLog::messages('notice'), static fn(string $message): bool => str_starts_with($message, 'The tokens of the session cannot be refreshed')));
        $browser->followRedirect();
        self::returnFromProvider($browser, self::authorizationRequest($browser->getResponse()));
        $browser->followRedirect();
        StubIdentityApi::answer('GET', StubIdentityApi::ME, StubIdentityApi::problem(401, ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401]));
        $browser->request('GET', self::APP . '/');
        StubIdentityApi::answer('POST', StubIdentityApi::SESSION, StubIdentityApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500]));
        $browser->restart();
        $browser->request('GET', self::APP . '/');
        self::returnFromProvider($browser, self::authorizationRequest($browser->getResponse()));

        $levels = array_unique(array_filter(array_column(CapturedLog::records(), 'level'), is_string(...)));
        foreach ([LogLevel::DEBUG, LogLevel::INFO, LogLevel::NOTICE, LogLevel::CRITICAL] as $level) {
            self::assertContains($level, $levels, sprintf('nothing was logged at %s', $level));
        }
        $tokens = StubOidcProvider::issuedTokens();
        self::assertCount(12, $tokens, 'three logins and a refresh issue three tokens each');
        $log = CapturedLog::output();
        foreach ($tokens as $token) {
            self::assertStringNotContainsString($token, $log);
        }
        self::assertStringNotContainsStringIgnoringCase('bearer ', $log);
    }

    /**
     * @return list<MockResponse>
     */
    private function failures(): array
    {
        return [
            StubIdentityApi::problem(404, ['type' => 'user-not-found', 'title' => 'User not found', 'status' => 404, 'detail' => 'No record.']),
            StubIdentityApi::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => [['propertyPath' => 'displayName', 'code' => null, 'message' => 'Too long.']]]),
            StubIdentityApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500]),
            new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502, 'response_headers' => ['Content-Type' => 'text/html']]),
            new MockResponse((static function (): iterable {
                yield '';
            })()),
        ];
    }
}
