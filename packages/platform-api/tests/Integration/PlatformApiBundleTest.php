<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Integration;

use GardenManager\Platform\Api\PlatformApiBundle;
use GardenManager\Platform\Api\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Api\Tests\Fixture\StaticCheck;
use GardenManager\Platform\Api\Tests\Fixture\TestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(PlatformApiBundle::class)]
final class PlatformApiBundleTest extends TestCase
{
    private ?TestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
    }

    public function testAnUnknownRouteIsANotFoundProblem(): void
    {
        $response = $this->request('/v1/nothing');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame(['type' => 'not-found', 'title' => 'Not Found', 'status' => 404], $this->json($response));
    }

    public function testNoAnswerIsSniffedOrStored(): void
    {
        foreach (['/health/live' => 200, '/throw/problem' => 404, '/v1/nothing' => 404, '/throw/unexpected' => 500] as $path => $status) {
            $response = $this->request($path);

            self::assertSame($status, $response->getStatusCode(), $path);
            self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $path);
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'), $path);
        }
    }

    public function testAProblemExceptionIsRenderedWithItsTypeAndLoggedAsAWarning(): void
    {
        $response = $this->request('/throw/problem');

        self::assertSame(
            ['type' => 'plant-not-found', 'title' => 'Plant not found', 'status' => 404, 'detail' => 'Plant 7 does not exist.'],
            $this->json($response),
        );
        $records = array_values(array_filter($this->logger()->records, static fn(array $record): bool => 'Plant 7 does not exist.' === $record['message']));
        self::assertCount(1, $records);
        self::assertSame(LogLevel::WARNING, $records[0]['level']);
        self::assertSame(7, $records[0]['context']['plant'] ?? null);
        self::assertNotContains(LogLevel::CRITICAL, array_column($this->logger()->records, 'level'));
    }

    public function testACursorThatNoListGaveIsTheCursorInvalidProblem(): void
    {
        $response = $this->request('/throw/cursor');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame(
            ['type' => 'cursor-invalid', 'title' => 'Invalid cursor', 'status' => 400, 'detail' => 'The cursor is not one that this list gave; start again from the first page.'],
            $this->json($response),
        );
        self::assertNotContains(LogLevel::CRITICAL, array_column($this->logger()->records, 'level'));
    }

    public function testAMappedExceptionOfAnotherLibraryIsAClientErrorLoggedAsAWarning(): void
    {
        $response = $this->request('/throw/serializer');

        self::assertSame(['type' => 'bad-request', 'title' => 'Bad Request', 'status' => 400], $this->json($response));
        self::assertContains(LogLevel::WARNING, array_column($this->logger()->records, 'level'));
        self::assertNotContains(LogLevel::CRITICAL, array_column($this->logger()->records, 'level'));
    }

    public function testAnApplicationsMappingAddsToTheDefaults(): void
    {
        self::assertSame(409, $this->request('/throw/conflict')->getStatusCode());
        self::assertNotContains(LogLevel::CRITICAL, array_column($this->logger()->records, 'level'));
    }

    public function testAnUnexpectedExceptionHidesItsMessageOutsideDebugMode(): void
    {
        $response = $this->request('/throw/other');

        self::assertSame(['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500], $this->json($response));
        self::assertContains(LogLevel::CRITICAL, array_column($this->logger()->records, 'level'));
    }

    public function testAnUnexpectedExceptionShowsItsMessageInDebugMode(): void
    {
        self::assertSame('Secret internals.', $this->json($this->request('/throw/other', true))['detail'] ?? null);
    }

    public function testARouteWithoutAnAuditClassificationAnswersNothing(): void
    {
        self::assertSame(500, $this->request('/unclassified')->getStatusCode());
        self::assertStringContainsString('The route "unclassified" has no audit classification.', implode("\n", array_column($this->logger()->records, 'message')));
    }

    public function testLivenessPasses(): void
    {
        $response = $this->request('/health/live');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'pass'], $this->json($response));
    }

    public function testReadinessRunsTheRegisteredChecks(): void
    {
        self::assertSame(['status' => 'pass', 'checks' => ['database' => 'pass', 'redis' => 'pass']], $this->json($this->request('/health/ready')));

        $redis = $this->kernel->getContainer()->get('check.redis');
        self::assertInstanceOf(StaticCheck::class, $redis);
        $redis->passes = false;
        $response = $this->kernel->handle(Request::create('/health/ready'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['status' => 'fail', 'checks' => ['database' => 'pass', 'redis' => 'fail']], $this->json($response));
    }

    private function request(string $path, bool $debug = false): Response
    {
        $this->kernel = new TestKernel('test', $debug);

        return $this->kernel->handle(Request::create($path));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(Response $response): array
    {
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private function logger(): RecordingLogger
    {
        $logger = $this->kernel?->getContainer()->get(RecordingLogger::class);
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }
}
