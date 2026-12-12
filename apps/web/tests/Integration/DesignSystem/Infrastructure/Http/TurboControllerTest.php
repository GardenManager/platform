<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\DesignSystem\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoApi;
use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoPlantNameType;
use GardenManager\Web\DesignSystem\Infrastructure\Http\TurboController;
use GardenManager\Web\Kernel;
use GardenManager\Web\Tests\Fixture\RecordingDemoApi;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

/**
 * The Turbo demo: a Turbo Frame that edits a plant in place, a Turbo Stream that changes three regions, a Live table,
 * and a Turbo Frame behind the login.
 */
#[CoversClass(TurboController::class)]
#[CoversClass(DemoPlantNameType::class)]
#[CoversClass(DemoApi::class)]
final class TurboControllerTest extends WebTestCase
{
    use SignsIn;

    private const string PAGE = self::APP . '/_components/turbo';
    private const string FRAME = 'design-system-turbo-plant';
    private const string STREAM_ACCEPT = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';
    private const string TOASTER = '#shell-toaster [data-slot=toast-viewport]';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->setServerParameter('HTTP_ORIGIN', self::APP);
        RecordingDemoApi::start();
        CapturedLog::clear();
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testThePageShowsAnExampleOfEachMechanismWithoutLogin(): void
    {
        $page = $this->browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSame('/_components/form', $page->filter('[data-test="turbo-drive"] a[data-test="drive-form"]')->attr('href'));
        $frame = $page->filter('[data-test="turbo-frame"] turbo-frame#' . self::FRAME);
        self::assertSame(TurboController::PLANT, $frame->filter('[data-test="plant-name"]')->text());
        self::assertSame('/_components/turbo/plant/edit', $frame->filter('a[data-test="rename"]')->attr('href'));
        self::assertSame('_top', $frame->filter('a[data-test="all-plants"]')->attr('data-turbo-frame'));
        self::assertSame('/_components/turbo/water', $page->filter('[data-test="turbo-stream"] form[data-test="water"]')->attr('action'));
        self::assertSame('No zone watered yet', $page->filter('#design-system-turbo-watered')->text());
        self::assertSame(['No watering yet'], $page->filter('#design-system-turbo-log li')->each(static fn(Crawler $line): string => $line->text()));
        self::assertCount(1, $page->filter('[data-test="turbo-live"] [data-controller~="live"]'));
        self::assertSame('/_components/turbo/session', $page->filter('turbo-frame#design-system-turbo-session a[data-test="session-load"]')->attr('href'));
        self::assertSame('session-expiry', $page->filter('html')->attr('data-controller'));
        self::assertSame('/login', $page->filter('html')->attr('data-session-expiry-login-url-value'));
    }

    public function testTheFrameLoadsTheFormInPlace(): void
    {
        $frame = $this->browser->request('GET', self::PAGE . '/plant/edit', server: ['HTTP_TURBO_FRAME' => self::FRAME]);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $frame->filter('turbo-frame#' . self::FRAME));
        self::assertCount(0, $frame->filter('[data-test="shell-main"]'), 'the answer is the frame alone');
        self::assertSame('/_components/turbo/plant/edit', $frame->filter('form[data-test="plant-name-form"]')->attr('action'));
        self::assertSame(TurboController::PLANT, $frame->filter('input#plant_name_name')->attr('value'));
        self::assertSame('/_components/turbo/plant', $frame->filter('a[data-test="cancel"]')->attr('href'));
    }

    public function testARefusedNameShowsItsErrorInTheFrameWith422(): void
    {
        $frame = $this->rename('');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('This field is required.', $frame->filter('turbo-frame#' . self::FRAME . ' #plant_name_name_error')->text());
        self::assertSame([['method' => 'PATCH', 'path' => '/v1/plants/Basil', 'body' => '{"name":null}']], self::sent());
    }

    public function testAConflictShowsAsAToastInTheFrame(): void
    {
        $frame = $this->rename('Busy');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $toast = $frame->filter('turbo-frame#' . self::FRAME . ' turbo-stream[action="prepend"]');
        self::assertSame(self::TOASTER, $toast->attr('targets'));
        self::assertStringContainsString('This could not be done. Please try again.', $toast->filter('template')->html());
        self::assertSame('Busy', $frame->filter('input#plant_name_name')->attr('value'));
    }

    public function testARenamedPlantRedirectsToItsFrameWithAToast(): void
    {
        $this->rename('Sage');

        self::assertResponseRedirects('/_components/turbo/plant', Response::HTTP_SEE_OTHER);
        $frame = $this->browser->followRedirect();
        self::assertSame('Sage', $frame->filter('turbo-frame#' . self::FRAME . ' [data-test="plant-name"]')->text());
        $toast = $frame->filter('turbo-frame#' . self::FRAME . ' turbo-stream[action="prepend"]');
        self::assertSame(self::TOASTER, $toast->attr('targets'));
        self::assertStringContainsString('Renamed to Sage', $toast->filter('template')->html());

        $page = $this->browser->request('GET', self::PAGE);
        self::assertSame('Sage', $page->filter('turbo-frame#' . self::FRAME . ' [data-test="plant-name"]')->text());
        self::assertCount(0, $page->filter('turbo-stream'), 'the page shows its flash messages in the toaster');
    }

    public function testWateringAZoneChangesThreeRegionsWithOneStream(): void
    {
        $this->water(2);
        $stream = $this->water(3);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        self::assertSame(
            [['update', '#design-system-turbo-watered'], ['update', '#design-system-turbo-log'], ['prepend', self::TOASTER]],
            $stream->filter('turbo-stream')->each(static fn(Crawler $action): array => [(string) $action->attr('action'), (string) $action->attr('targets')]),
        );
        self::assertStringContainsString('2 waterings', $stream->filter('turbo-stream')->eq(0)->html());
        $log = new Crawler('<ul>' . $stream->filter('turbo-stream')->eq(1)->filter('template')->html() . '</ul>');
        self::assertSame(['Zone 3 watered', 'Zone 2 watered'], $log->filter('li')->each(static fn(Crawler $line): string => $line->text()));
        self::assertStringContainsString('Zone 3 is watered', $stream->filter('turbo-stream')->eq(2)->html());
    }

    public function testTheLogKeepsTheLatestWaterings(): void
    {
        foreach ([1, 2, 3, 1, 2, 3] as $zone) {
            $this->water($zone);
        }

        $page = $this->browser->request('GET', self::PAGE);

        self::assertSame('6 waterings', $page->filter('#design-system-turbo-watered')->text());
        self::assertCount(TurboController::LOG_SIZE, $page->filter('#design-system-turbo-log li'));
        self::assertSame('Zone 3 watered', $page->filter('#design-system-turbo-log li')->first()->text());
    }

    public function testWithoutTurboAWateringShowsThePageAgain(): void
    {
        $this->browser->request('POST', self::PAGE . '/water', ['zone' => '1', '_token' => 'csrf-token']);

        self::assertResponseRedirects('/_components/turbo', Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertSame('1 watering', $page->filter('#design-system-turbo-watered')->text());
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>, int}>
     */
    public static function refusedWaterings(): iterable
    {
        yield 'another origin' => [['zone' => '1', '_token' => 'csrf-token'], ['HTTP_ORIGIN' => 'https://evil.example'], Response::HTTP_FORBIDDEN];
        yield 'an unknown zone' => [['zone' => '4', '_token' => 'csrf-token'], [], Response::HTTP_BAD_REQUEST];
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     */
    #[DataProvider('refusedWaterings')]
    public function testARefusedWateringChangesNothing(array $fields, array $headers, int $status): void
    {
        $this->browser->request('POST', self::PAGE . '/water', $fields, server: ['HTTP_ACCEPT' => self::STREAM_ACCEPT, ...$headers]);

        self::assertResponseStatusCodeSame($status);
        $page = $this->browser->request('GET', self::PAGE);
        self::assertSame('No zone watered yet', $page->filter('#design-system-turbo-watered')->text());
    }

    public function testTheFrameBehindTheLoginIsA401WithTheMarkerWithoutALogin(): void
    {
        $this->browser->request('GET', self::PAGE . '/session', server: ['HTTP_TURBO_FRAME' => 'design-system-turbo-session']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertResponseHeaderSame(LoginEntryPoint::MARKER, '1');
        self::assertFalse($this->browser->getResponse()->headers->has('Location'));
    }

    public function testTheFrameBehindTheLoginShowsTheSignedInUser(): void
    {
        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        StubIdentityApi::start('cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'Alice Example');
        self::signIn($this->browser);

        $frame = $this->browser->request('GET', self::PAGE . '/session', server: ['HTTP_TURBO_FRAME' => 'design-system-turbo-session']);

        self::assertResponseIsSuccessful();
        self::assertSame('Loaded for Alice Example', $frame->filter('turbo-frame#design-system-turbo-session [data-test="session-loaded"]')->text());
    }

    public function testTheTableBehindTheLoginRendersOnAPageWithoutLoginAndAnswersBehindIt(): void
    {
        $page = $this->browser->request('GET', self::PAGE);
        self::assertSame('/_components/turbo/table', $page->filter('[data-test="turbo-session-expiry"] a[data-test="session-table"]')->attr('href'));

        $page = $this->browser->request('GET', self::PAGE . '/table');

        self::assertResponseIsSuccessful();
        $table = $page->filter('[data-test="turbo-table"] [data-controller~="live"]');
        self::assertStringStartsWith('/_live/DesignSystem:DataTable', (string) $table->attr('data-live-url-value'));
        self::assertSame('Basil', $table->filter('tbody tr td:first-child')->first()->text());
    }

    public function testTheDemoDoesNotExistInProduction(): void
    {
        $kernel = new Kernel('prod', false);
        $kernel->boot();

        try {
            $router = $kernel->getContainer()->get('router');
            self::assertInstanceOf(RouterInterface::class, $router);
            foreach (['design_system_turbo', 'design_system_turbo_plant', 'design_system_turbo_plant_edit', 'design_system_turbo_water', 'design_system_turbo_table', 'design_system_turbo_session'] as $route) {
                self::assertNull($router->getRouteCollection()->get($route), $route);
            }
            self::assertNotNull($router->getRouteCollection()->get('authentication_login'));
        } finally {
            $kernel->shutdown();
        }
    }

    private function rename(string $name): Crawler
    {
        $form = $this->browser->request('GET', self::PAGE . '/plant/edit', server: ['HTTP_TURBO_FRAME' => self::FRAME])
            ->filter('form[data-test="plant-name-form"]')->form(['plant_name[name]' => $name]);

        return $this->browser->submit($form, serverParameters: ['HTTP_TURBO_FRAME' => self::FRAME, 'HTTP_ACCEPT' => self::STREAM_ACCEPT]);
    }

    private function water(int $zone): Crawler
    {
        return $this->browser->request('POST', self::PAGE . '/water', ['zone' => (string) $zone, '_token' => 'csrf-token'], server: ['HTTP_ACCEPT' => self::STREAM_ACCEPT]);
    }

    /**
     * @return list<array{method: string, path: string, body: string}>
     */
    private static function sent(): array
    {
        return array_map(
            static fn(array $request): array => ['method' => $request['method'], 'path' => $request['path'], 'body' => $request['body']],
            RecordingDemoApi::requests(),
        );
    }
}
