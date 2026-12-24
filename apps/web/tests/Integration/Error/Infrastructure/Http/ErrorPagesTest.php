<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Error\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiServerError;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoFailingPlants;
use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoProblemTypes;
use GardenManager\Web\DesignSystem\Infrastructure\Http\ErrorsController;
use GardenManager\Web\Error\Infrastructure\Http\ErrorPageRenderer;
use GardenManager\Web\Error\Infrastructure\Http\NotFoundController;
use GardenManager\Web\Error\Infrastructure\Http\PresentApiFailures;
use GardenManager\Web\Error\Infrastructure\Http\PresentedApiFailure;
use GardenManager\Web\Error\Infrastructure\Presentation\RegisteredApiFailures;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use GardenManager\Web\Tests\Fixture\ExtraNavigation;
use GardenManager\Web\Tests\Fixture\RecordingDemoApi;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * What web shows when a call of a service API fails, or web fails itself: the error pages in the app shell and without
 * it, the 404 of an unknown URL, the trace id of a 500, and the answers to Turbo Frames, submissions of Turbo and Live
 * Components.
 */
#[CoversClass(PresentApiFailures::class)]
#[CoversClass(PresentedApiFailure::class)]
#[CoversClass(ErrorPageRenderer::class)]
#[CoversClass(TurboRequest::class)]
#[CoversClass(NotFoundController::class)]
#[CoversClass(RegisteredApiFailures::class)]
#[CoversClass(ErrorsController::class)]
#[CoversClass(DemoProblemTypes::class)]
#[CoversClass(DemoFailingPlants::class)]
final class ErrorPagesTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string NAME = 'Alice Example';
    private const string ERRORS = self::APP . '/_components/errors';
    private const string TURBO_STREAM = 'text/vnd.turbo-stream.html';
    private const string TOASTER = '#shell-toaster [data-slot=toast-viewport]';

    private const string FORBIDDEN = 'You do not have permission to see this.';
    private const string NOT_FOUND = 'What you are looking for does not exist or was removed.';
    private const string SERVER_ERROR = 'Your request could not be completed. Please try again in a moment.';
    private const string TOAST = 'This could not be done. Please try again.';

    private KernelBrowser $browser;
    private ?RecordedSpans $spans = null;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, self::NAME);
        StubIdentityApi::start(self::PRINCIPAL_ID, self::NAME);
        RecordingDemoApi::start();
        ExtraNavigation::reset();
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        $this->spans?->stop();
        ExtraNavigation::reset();
        parent::tearDown();
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    /**
     * @return iterable<string, array{MockResponse, int, string, string}>
     */
    public static function failedCalls(): iterable
    {
        yield 'a 403' => [StubIdentityApi::problem(403, ['type' => 'forbidden', 'title' => 'Forbidden', 'status' => 403]), Response::HTTP_FORBIDDEN, 'Access denied', self::FORBIDDEN];
        yield 'a 404' => [StubIdentityApi::problem(404, ['type' => 'user-not-found', 'title' => 'User not found', 'status' => 404, 'detail' => 'No user record.']), Response::HTTP_NOT_FOUND, 'Not found', self::NOT_FOUND];
        yield 'a 500' => [StubIdentityApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500, 'detail' => 'The database is gone.']), Response::HTTP_BAD_GATEWAY, 'Something went wrong', self::SERVER_ERROR];
        yield 'a 502 of a proxy' => [new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502, 'response_headers' => ['Content-Type' => 'text/html']]), Response::HTTP_BAD_GATEWAY, 'Something went wrong', self::SERVER_ERROR];
        yield 'a timeout' => [new MockResponse((static function (): iterable {
            yield '';
        })()), Response::HTTP_GATEWAY_TIMEOUT, 'Something went wrong', self::SERVER_ERROR];
        yield 'no connection' => [new MockResponse('', ['error' => 'Could not resolve host: api.test']), Response::HTTP_SERVICE_UNAVAILABLE, 'Something went wrong', self::SERVER_ERROR];
    }

    #[DataProvider('failedCalls')]
    public function testAFailedCallOfAPageIsTheErrorPageOfItsStatusInTheAppShell(MockResponse $answer, int $status, string $title, string $message): void
    {
        $this->spans = RecordedSpans::start();
        self::signIn($this->browser);
        StubIdentityApi::answer('GET', StubIdentityApi::ME, $answer);

        $page = $this->browser->request('GET', self::APP . '/');

        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
        $error = $page->filter('[data-test="shell-main"] [data-test="error-page"]');
        self::assertSame((string) $status, $error->attr('data-status'));
        self::assertSame($title, $error->filter('[data-test="error-title"]')->text());
        self::assertSame($message, $error->filter('[data-test="error-message"]')->text());
        self::assertSame($title, $page->filter('title')->text());
        self::assertSame([$title], $page->filter('[data-slot="breadcrumb-page"]')->each(static fn(Crawler $item): string => $item->text()));
        self::assertSame(self::NAME, $page->filter('[data-test="user-name"]')->text());
        self::assertSame('/', $error->filter('[data-test="error-home"]')->attr('href'));
        self::assertSame('no-cache', $page->filter('meta[name="turbo-cache-control"]')->attr('content'));
        self::assertSame('true', $page->filter('[data-test="kept-forms"]')->attr('data-kept-forms-error-page-value'), 'the entered values wait for the page');
        self::assertCount($status >= 500 ? 1 : 0, $error->filter('[data-test="error-reference"]'));
        self::assertNoDetail();
    }

    public function testTheReferenceOfThe500PageIsTheTraceIdOfTheRequestInTheLogs(): void
    {
        $this->spans = RecordedSpans::start();
        self::signIn($this->browser);
        StubIdentityApi::answer('GET', StubIdentityApi::ME, StubIdentityApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500]));
        $this->spans->clear();
        CapturedLog::clear();

        $page = $this->browser->request('GET', self::APP . '/');

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_GATEWAY);
        $reference = $page->filter('[data-test="error-reference"]');
        $traceId = (string) $reference->attr('data-trace-id');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $traceId);
        self::assertSame('Reference: ' . $traceId, $reference->text());
        $failures = array_values(array_filter(CapturedLog::records(), static fn(array $record): bool => 'critical' === ($record['level'] ?? null)));
        self::assertCount(1, $failures);
        self::assertSame($traceId, $failures[0]['trace_id'] ?? null);
        self::assertSame([PresentedApiFailure::class], CapturedLog::exceptionClasses('critical'));
        $context = $failures[0]['context'] ?? null;
        self::assertIsArray($context);
        self::assertIsArray($context['exception'] ?? null);
        self::assertIsArray($context['exception']['previous'] ?? null);
        self::assertSame(ApiServerError::class, $context['exception']['previous']['class'] ?? null);
        $servers = array_filter($this->spans->spans(), static fn(SpanDataInterface $span): bool => SpanKind::KIND_SERVER === $span->getKind());
        self::assertNotSame([], $servers);
        foreach ($servers as $server) {
            self::assertSame($traceId, $server->getTraceId());
        }
    }

    public function testWithoutATraceThe500PageNamesNoReference(): void
    {
        self::signIn($this->browser);
        StubIdentityApi::answer('GET', StubIdentityApi::ME, StubIdentityApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500]));

        $page = $this->browser->request('GET', self::APP . '/');

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_GATEWAY);
        self::assertCount(1, $page->filter('[data-test="error-page"]'));
        self::assertCount(0, $page->filter('[data-test="error-reference"]'));
    }

    public function testA403AndA404AreLoggedAsWarningsAndA5xxAsCritical(): void
    {
        self::signIn($this->browser);
        foreach ([403, 404, 500] as $status) {
            StubIdentityApi::answer('GET', StubIdentityApi::ME, StubIdentityApi::problem($status, ['type' => 'any', 'title' => 'Any', 'status' => $status]));
            $this->browser->request('GET', self::APP . '/');
        }

        self::assertSame([PresentedApiFailure::class, PresentedApiFailure::class], CapturedLog::exceptionClasses('warning'));
        self::assertSame([PresentedApiFailure::class], CapturedLog::exceptionClasses('critical'));
    }

    public function testAVisitorWhoIsNotSignedInSeesTheErrorPageWithoutTheAppShell(): void
    {
        $page = $this->browser->request('GET', self::ERRORS . '/api/server-error');

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_GATEWAY);
        self::assertSame(self::SERVER_ERROR, $page->filter('[data-test="error-layout"] [data-test="error-page"] [data-test="error-message"]')->text());
        self::assertCount(0, $page->filter('[data-test="shell-header"]'));
    }

    public function testAProblemTypeThatAModuleRegisteredShowsItsTextAndAnUnknownTypeTheGenericOne(): void
    {
        $registered = $this->browser->request('GET', self::ERRORS . '/api/plant-gone');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('This plant was removed from the garden.', $registered->filter('[data-test="error-message"]')->text());

        $unknown = $this->browser->request('GET', self::ERRORS . '/api/not-found');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(self::NOT_FOUND, $unknown->filter('[data-test="error-message"]')->text());
    }

    public function testAnUnknownUrlIsThe404PageInTheAppShellForASignedInUser(): void
    {
        self::signIn($this->browser);

        $page = $this->browser->request('GET', self::APP . '/gardens/unknown');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(self::NOT_FOUND, $page->filter('[data-test="shell-main"] [data-test="error-page"] [data-test="error-message"]')->text());
        self::assertSame(self::NAME, $page->filter('[data-test="user-name"]')->text());
    }

    public function testAnUnknownUrlSendsAVisitorToTheLoginFirst(): void
    {
        $this->browser->request('GET', self::APP . '/gardens/unknown');

        self::authorizationRequest($this->browser->getResponse());
    }

    public function testAnUnknownUrlOfAPublicPathIsThe404PageWithoutTheAppShell(): void
    {
        foreach (['/_components/unknown', '/oidc/unknown', '/health/unknown'] as $path) {
            $page = $this->browser->request('GET', self::APP . $path);

            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $path);
            self::assertSame(self::NOT_FOUND, $page->filter('[data-test="error-layout"] [data-test="error-message"]')->text(), $path);
        }
    }

    public function testAccessThatWebDeniesIsThe403PageInTheAppShell(): void
    {
        self::signIn($this->browser);

        $page = $this->browser->request('GET', self::ERRORS . '/denied');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(self::FORBIDDEN, $page->filter('[data-test="shell-main"] [data-test="error-message"]')->text());
    }

    public function testAVisitorSignsInFirstWhereWebDeniesAccess(): void
    {
        $this->browser->request('GET', self::ERRORS . '/denied');

        self::authorizationRequest($this->browser->getResponse());
    }

    public function testAnyOtherExceptionIsThe500PageWithTheReferenceOfItsTrace(): void
    {
        $this->spans = RecordedSpans::start();

        $page = $this->browser->request('GET', self::ERRORS . '/unexpected');

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertSame('Something went wrong', $page->filter('[data-test="error-title"]')->text());
        self::assertSame(self::SERVER_ERROR, $page->filter('[data-test="error-message"]')->text());
        self::assertCount(1, $page->filter('[data-test="error-reference"]'));
        self::assertStringNotContainsString('The error demo fails in web.', (string) $this->browser->getResponse()->getContent());
        self::assertNoDetail();
    }

    public function testWhenTheAppShellFailsTheErrorPageShowsWithoutIt(): void
    {
        self::signIn($this->browser);
        StubIdentityApi::answer('GET', StubIdentityApi::ME, StubIdentityApi::problem(404, ['type' => 'user-not-found', 'title' => 'User not found', 'status' => 404]));
        ExtraNavigation::fail(new RuntimeException('The navigation is broken.'));

        $page = $this->browser->request('GET', self::APP . '/');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(self::NOT_FOUND, $page->filter('[data-test="error-layout"] [data-test="error-message"]')->text());
        self::assertCount(0, $page->filter('[data-test="shell-header"]'));
        self::assertCount(1, array_filter(
            CapturedLog::messages('warning'),
            static fn(string $message): bool => str_starts_with($message, 'The error page could not be rendered in the app shell; it is rendered without: '),
        ));
    }

    public function testAFailureInATurboFrameShowsInsideTheFrame(): void
    {
        $frame = $this->browser->request('GET', self::ERRORS . '/api/not-found', server: ['HTTP_TURBO_FRAME' => 'design-system-errors-frame']);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $error = $frame->filter('turbo-frame#design-system-errors-frame [data-test="error-frame"][role="alert"]');
        self::assertSame('404', $error->attr('data-status'));
        self::assertSame('Not found', $error->filter('[data-slot="alert-title"]')->text());
        self::assertSame(self::NOT_FOUND, $error->filter('[data-test="error-message"]')->text());
        self::assertCount(0, $frame->filter('[data-test="error-page"], [data-test="shell-header"]'));
    }

    public function testAnErrorOfTheApiInATurboFrameNamesTheReferenceOfItsTrace(): void
    {
        $this->spans = RecordedSpans::start();

        $frame = $this->browser->request('GET', self::ERRORS . '/api/server-error', server: ['HTTP_TURBO_FRAME' => 'design-system-errors-frame']);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_GATEWAY);
        $reference = $frame->filter('turbo-frame#design-system-errors-frame [data-test="error-reference"]');
        $traceId = (string) $reference->attr('data-trace-id');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $traceId);
        self::assertSame('Reference: ' . $traceId, $reference->text());
    }

    public function testAConflictOfATurboFrameShowsAsAnErrorInsideTheFrame(): void
    {
        $frame = $this->browser->request('GET', self::ERRORS . '/api/busy', server: ['HTTP_TURBO_FRAME' => 'design-system-errors-frame']);

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertSame(self::SERVER_ERROR, $frame->filter('turbo-frame#design-system-errors-frame [data-test="error-message"]')->text());
    }

    public function testALimitOfTheApiIsAToastOverThePageOrAPageOf429(): void
    {
        $text = 'Too many requests came from your account or your network. Please try again in 30 seconds.';

        $this->browser->request('POST', self::ERRORS . '/api/limited', server: ['HTTP_ACCEPT' => self::TURBO_STREAM . ', text/html, application/xhtml+xml']);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSame([['error', $text, null]], $this->toasts());

        $page = $this->browser->request('GET', self::ERRORS . '/api/limited');
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertResponseHeaderSame('Retry-After', '30');
        self::assertSame(['Too many requests', $text], [$page->filter('[data-test=error-title]')->text(), $page->filter('[data-test=error-message]')->text()]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function conflicts(): iterable
    {
        yield 'a conflict of an unknown type' => ['busy', self::TOAST];
        yield 'a conflict of a registered type' => ['resting', 'This bed rests this season. Choose another one.'];
    }

    #[DataProvider('conflicts')]
    public function testAConflictOfASubmissionOfTurboIsAToastOverThePage(string $failure, string $message): void
    {
        $this->browser->request('POST', self::ERRORS . '/api/' . $failure, server: ['HTTP_ACCEPT' => self::TURBO_STREAM . ', text/html, application/xhtml+xml']);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertResponseHeaderSame('Content-Type', self::TURBO_STREAM . '; charset=UTF-8');
        self::assertSame([['error', $message, null]], $this->toasts());
    }

    public function testAConflictOfASubmissionWithoutTurboIsThe500Page(): void
    {
        $page = $this->browser->request('POST', self::ERRORS . '/api/busy');

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertSame(self::SERVER_ERROR, $page->filter('[data-test="error-page"] [data-test="error-message"]')->text());
    }

    public function testAFailureShownAsAPageAnswersASubmissionOfTurboWithThePage(): void
    {
        $page = $this->browser->request('POST', self::ERRORS . '/api/forbidden', server: ['HTTP_ACCEPT' => self::TURBO_STREAM . ', text/html, application/xhtml+xml']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
        self::assertSame(self::FORBIDDEN, $page->filter('[data-test="error-page"] [data-test="error-message"]')->text());
    }

    public function testAFailureOfALiveComponentIsAToastWhileTheComponentKeepsItsState(): void
    {
        $this->spans = RecordedSpans::start();
        $this->browser->setServerParameter('HTTP_X_LIVE_URL', '/_components/errors');
        $table = $this->createLiveComponent('DesignSystem:DemoDataTable', ['source' => 'design_system.demo_failing_plants'], $this->browser);
        $rows = $table->render()->crawler()->filter('tbody tr');
        self::assertCount(5, $rows);
        $next = (string) $table->render()->crawler()->filter('a[rel="next"]')->attr('data-live-cursor-param');
        // TestLiveComponent lets exceptions through the browser.
        $this->browser->catchExceptions(true);

        $table->call('goTo', ['cursor' => $next]);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $table->response()->getStatusCode());
        self::assertSame(self::TURBO_STREAM . '; charset=UTF-8', $table->response()->headers->get('Content-Type'));
        $toasts = $this->toasts();
        self::assertCount(1, $toasts);
        [$type, $title, $description] = $toasts[0];
        self::assertSame('error', $type);
        self::assertSame(self::SERVER_ERROR, $title);
        self::assertMatchesRegularExpression('/^Reference: [0-9a-f]{32}$/', (string) $description);
    }

    public function testAFailureOfALiveComponentWithoutAnApiCallIsAToastToo(): void
    {
        $this->browser->request('POST', self::APP . '/_components/live/DesignSystem:DemoDataTable', ['data' => json_encode(['props' => ['source' => 'design_system.demo_plants']], JSON_THROW_ON_ERROR)]);

        self::assertGreaterThanOrEqual(400, $this->browser->getResponse()->getStatusCode());
        self::assertSame(self::TURBO_STREAM . '; charset=UTF-8', $this->browser->getResponse()->headers->get('Content-Type'));
        self::assertSame('error', $this->toasts()[0][0] ?? null);
    }

    /**
     * The toasts that the Turbo Stream of the last response prepends to the toaster: type, title and description.
     *
     * @return list<array{string, string, string|null}>
     */
    private function toasts(): array
    {
        $stream = new Crawler((string) $this->browser->getResponse()->getContent());
        $prepend = $stream->filter('turbo-stream[action="prepend"]');
        self::assertCount(1, $prepend);
        self::assertSame(self::TOASTER, $prepend->attr('targets'));

        return new Crawler($prepend->filter('template')->html())->filter('[data-slot="toast"]')->each(static function (Crawler $toast): array {
            $description = $toast->filter('[data-test="toast-description"]');

            return [
                (string) $toast->attr('data-type'),
                $toast->filter('[data-slot="toast-title"]')->text(),
                0 === $description->count() ? null : $description->text(),
            ];
        });
    }

    /**
     * The page shows neither the detail of the API, nor its URL, nor a class or a stack trace.
     */
    private function assertNoDetail(): void
    {
        $content = (string) $this->browser->getResponse()->getContent();
        foreach (['The database is gone.', 'No user record.', StubIdentityApi::ME, 'Exception', 'Stack trace', '.php'] as $detail) {
            self::assertStringNotContainsString($detail, $content);
        }
    }
}
