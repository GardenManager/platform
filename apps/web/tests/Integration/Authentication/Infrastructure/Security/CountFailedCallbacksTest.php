<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use Closure;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Web\Authentication\Infrastructure\Security\CountFailedCallbacks;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginFailureReason;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginMetrics;
use GardenManager\Web\Authentication\Infrastructure\Security\MarkCodeExchange;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use OpenTelemetry\API\Trace\SpanKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Redis;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The metric and the log line of a callback that ends without a login, as a request worker exports them.
 */
#[CoversClass(CountFailedCallbacks::class)]
#[CoversClass(LoginFailureReason::class)]
#[CoversClass(LoginMetrics::class)]
#[CoversClass(MarkCodeExchange::class)]
final class CountFailedCallbacksTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string MESSAGE = 'A callback of the provider ended without a login: ';
    /** What a request or the provider says, which is in neither the metric nor the line. */
    private const string FOREIGN = 'foreign-text';

    private KernelBrowser $browser;
    private RecordedSpans $spans;
    private RecordedMetrics $metrics;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        CapturedLog::clear();
        $this->spans = RecordedSpans::start();
        $this->metrics = RecordedMetrics::startInRequestWorker();
    }

    protected function tearDown(): void
    {
        $this->metrics->stop();
        $this->spans->stop();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}> the query of the callback and the status of its answer
     */
    public static function callbacksOfNoStartedLogin(): iterable
    {
        yield 'an unknown state' => [['code' => self::FOREIGN, 'state' => self::FOREIGN], 302];
        yield 'an unknown state with an error' => [['error' => self::FOREIGN, 'error_description' => self::FOREIGN, 'state' => self::FOREIGN], 302];
        yield 'no state' => [['code' => self::FOREIGN], 302];
        yield 'a state that is no text' => [['code' => self::FOREIGN, 'state' => [self::FOREIGN]], 400];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('callbacksOfNoStartedLogin')]
    public function testACallbackWithoutASessionIsAnUnknownState(array $query, int $status): void
    {
        $this->browser->request('GET', self::APP . '/oidc/callback?' . http_build_query($query));

        self::assertResponseStatusCodeSame($status);
        $this->assertCounted('unknown-state');
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('callbacksOfNoStartedLogin')]
    public function testACallbackBesideALoginUnderWayIsAnUnknownState(array $query, int $status): void
    {
        $this->startLogin();

        $this->browser->request('GET', self::APP . '/oidc/callback?' . http_build_query($query));

        self::assertResponseStatusCodeSame($status);
        $this->assertCounted('unknown-state');
    }

    public function testAReloadedCallbackOfASignedInUserIsAnUnknownState(): void
    {
        $query = $this->startLogin();
        self::returnFromProvider($this->browser, $query);

        self::returnFromProvider($this->browser, $query);

        self::assertResponseRedirects(self::APP . '/login/failed');
        $this->assertCounted('unknown-state', self::secrets($query), self::PRINCIPAL_ID);
    }

    /**
     * @return iterable<string, array{array<string, string>, 1?: Closure(): void}> the query besides the state, and what happens before the callback
     */
    public static function refusedLogins(): iterable
    {
        yield 'an error' => [['error' => 'access_denied', 'error_description' => self::FOREIGN]];
        yield 'an error of its own' => [['error' => self::FOREIGN]];
        yield 'another issuer' => [['code' => self::FOREIGN, 'iss' => 'https://' . self::FOREIGN . '/']];
        yield 'no code' => [[]];
        yield 'no discovery document' => [['code' => self::FOREIGN], static function (): void {
            StubOidcProvider::answer(StubOidcProvider::DISCOVERY, new MockResponse(self::FOREIGN, ['http_code' => 503]));
        }];
    }

    /**
     * @param array<string, string>  $query
     * @param (Closure(): void)|null $before
     */
    #[DataProvider('refusedLogins')]
    public function testAStartedLoginThatTheProviderDoesNotGrantIsAnErrorOfTheProvider(array $query, ?Closure $before = null): void
    {
        $started = $this->startLogin();
        if (null !== $before) {
            $before();
        }

        $this->browser->request('GET', self::APP . '/oidc/callback?' . http_build_query([...$query, 'state' => $started['state'] ?? '']));

        self::assertResponseRedirects(self::APP . '/login/failed');
        $this->assertCounted('provider-error', self::secrets($started));
    }

    /**
     * @return iterable<string, array{Closure(): void}> what happens before the callback
     */
    public static function failedExchanges(): iterable
    {
        yield 'a refused code' => [static function (): void {
            StubOidcProvider::answer(StubOidcProvider::TOKEN, StubOidcProvider::refusal(self::FOREIGN));
        }];
        yield 'a token endpoint that is away' => [static function (): void {
            StubOidcProvider::answer(StubOidcProvider::TOKEN, new MockResponse('', ['error' => self::FOREIGN]));
        }];
        yield 'no tokens' => [static function (): void {
            StubOidcProvider::answer(StubOidcProvider::TOKEN, new MockResponse('{}', ['response_headers' => ['Content-Type' => 'application/json']]));
        }];
        yield 'an ID token of another login' => [static function (): void {
            StubOidcProvider::expectNonce(self::FOREIGN);
        }];
        yield 'no keys' => [static function (): void {
            StubOidcProvider::answer(StubOidcProvider::JWKS, new MockResponse(self::FOREIGN, ['http_code' => 503]));
        }];
        yield 'no claims of the user' => [static function (): void {
            StubOidcProvider::answer(StubOidcProvider::USERINFO, new MockResponse(self::FOREIGN, ['http_code' => 503]));
        }];
        yield 'claims without the subject' => [static function (): void {
            StubOidcProvider::answer(StubOidcProvider::USERINFO, new MockResponse('{"name":"' . self::FOREIGN . '"}', ['response_headers' => ['Content-Type' => 'application/json']]));
        }];
    }

    /**
     * @param Closure(): void $before
     */
    #[DataProvider('failedExchanges')]
    public function testAFailureOnceTheExchangeBeganIsAFailedExchange(Closure $before): void
    {
        $query = $this->startLogin();
        StubOidcProvider::expectNonce($query['nonce'] ?? '');
        $before();

        $this->browser->request('GET', self::APP . '/oidc/callback?' . http_build_query(['code' => 'the-code', 'state' => $query['state'] ?? '']));

        self::assertResponseRedirects(self::APP . '/login/failed');
        $this->assertCounted('code-exchange', self::secrets($query));
    }

    public function testAFailedLoginHookHasItsOwnReason(): void
    {
        StubIdentityApi::answer('POST', StubIdentityApi::SESSION, StubIdentityApi::problem(500, ['type' => self::FOREIGN, 'title' => self::FOREIGN, 'status' => 500]));
        $query = $this->startLogin();

        self::returnFromProvider($this->browser, $query);

        self::assertResponseStatusCodeSame(500);
        $this->assertCounted('login-hook', self::secrets($query));
    }

    public function testALoginWhoseTokensCannotBeStoredIsAnInternalError(): void
    {
        $this->browser->disableReboot();
        self::getContainer()->set(TokenStore::class, new TokenStore(new Redis(), random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES), 600));
        $query = $this->startLogin();

        self::returnFromProvider($this->browser, $query);

        self::assertResponseStatusCodeSame(500);
        $this->assertCounted('internal-error', self::secrets($query));
    }

    public function testAFailedCallbackWhoseAnswerFailsTooIsCountedOnce(): void
    {
        $this->browser->disableReboot();
        $this->browser->request('GET', self::APP . '/oidc/callback?' . http_build_query(['code' => self::FOREIGN, 'state' => self::FOREIGN]));
        $listener = self::getContainer()->get(CountFailedCallbacks::class);
        self::assertInstanceOf(CountFailedCallbacks::class, $listener);

        $listener->onException(new ExceptionEvent(
            $this->browser->getKernel(),
            $this->browser->getRequest(),
            HttpKernelInterface::MAIN_REQUEST,
            new RuntimeException('The session cannot be saved.'),
        ));

        $this->assertCounted('unknown-state');
    }

    public function testALoginIsNotCounted(): void
    {
        self::signIn($this->browser);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->metrics->points(LoginMetrics::FAILURES));
        self::assertSame([], $this->lines());
    }

    public function testAFailureOfAnotherPageIsNotCounted(): void
    {
        self::signIn($this->browser);
        StubIdentityApi::answer('GET', StubIdentityApi::ME, StubIdentityApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500]));

        $this->browser->request('GET', self::APP . '/');

        self::assertResponseStatusCodeSame(502);
        self::assertSame([], $this->metrics->points(LoginMetrics::FAILURES));
        self::assertSame([], $this->lines());
    }

    public function testAWorkerJudgesEachCallbackByItsOwnRequest(): void
    {
        $this->browser->disableReboot();
        $query = $this->startLogin();
        StubOidcProvider::answer(StubOidcProvider::TOKEN, StubOidcProvider::refusal('invalid_grant'));
        self::returnFromProvider($this->browser, $query);
        self::returnFromProvider($this->browser, $query);

        $reasons = array_column(array_column($this->lines(), 'context'), 'reason');
        self::assertSame(['code-exchange', 'unknown-state'], $reasons);
        self::assertSame([1, 1], $this->metrics->values(LoginMetrics::FAILURES));
    }

    /**
     * Goes to the provider and returns the query of the authorization request.
     *
     * @return array<string, string>
     */
    private function startLogin(): array
    {
        $this->browser->request('GET', self::APP . '/');

        return self::authorizationRequest($this->browser->getResponse());
    }

    /**
     * @param array<string, string> $query of the authorization request
     *
     * @return list<string>
     */
    private static function secrets(array $query): array
    {
        return [
            $query['state'] ?? self::fail('no state'),
            $query['nonce'] ?? self::fail('no nonce'),
            $query['code_challenge'] ?? self::fail('no code challenge'),
        ];
    }

    /**
     * Asserts one count and one log line with $reason and the trace of the last request, and nothing else in them but
     * the principal id that every line of a signed-in user has.
     *
     * @param list<string> $secrets
     */
    private function assertCounted(string $reason, array $secrets = [], ?string $principalId = null): void
    {
        self::assertSame([['value' => 1, 'attributes' => ['reason' => $reason]]], $this->metrics->points(LoginMetrics::FAILURES));

        $lines = $this->lines();
        self::assertCount(1, $lines);
        $line = $lines[0];
        self::assertSame('warning', $line['level'] ?? null);
        self::assertSame(self::MESSAGE . $reason, $line['message'] ?? null);
        self::assertSame(['reason' => $reason], $line['context'] ?? null);
        self::assertSame($this->callbackTrace(), $line['trace_id'] ?? null);
        self::assertSame($principalId, $line['principal_id'] ?? null);
        $written = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        foreach ([self::FOREIGN, 'the-code', self::SUBJECT, 'Alice', 'example.com', ...$secrets, ...StubOidcProvider::issuedTokens()] as $value) {
            self::assertStringNotContainsString($value, $written);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(): array
    {
        return array_values(array_filter(
            CapturedLog::records(),
            static fn(array $record): bool => is_string($message = $record['message'] ?? null) && str_starts_with($message, self::MESSAGE),
        ));
    }

    private function callbackTrace(): string
    {
        $traces = [];
        foreach ($this->spans->spans() as $span) {
            if (SpanKind::KIND_SERVER === $span->getKind() && str_contains($span->getName(), '_oidc_login_callback_main')) {
                $traces[] = $span->getTraceId();
            }
        }

        return [] === $traces ? self::fail('No span of the callback.') : array_last($traces);
    }
}
