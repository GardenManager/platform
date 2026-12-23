<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Integration\Concurrency;

use GardenManager\Platform\Api\Concurrency\ConditionalRequests;
use GardenManager\Platform\Api\Concurrency\ExpectedVersion;
use GardenManager\Platform\Api\Concurrency\IfMatchMissing;
use GardenManager\Platform\Api\Exception\VersionStale;
use GardenManager\Platform\Api\Tests\Fixture\Idempotency\IdempotencyKernel;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(ConditionalRequests::class)]
#[CoversClass(ExpectedVersion::class)]
#[CoversClass(IfMatchMissing::class)]
#[CoversClass(VersionStale::class)]
final class ConditionalRequestsTest extends TestCase
{
    private IdempotencyKernel $kernel;

    protected function setUp(): void
    {
        $this->kernel = new IdempotencyKernel('test', false);
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    #[TestWith(['"3"'])]
    #[TestWith(['"3-gzip"'])]
    #[TestWith(['"3-br"'])]
    #[TestWith(['"3-zstd"'])]
    public function testAPatchWithTheTagOfTheCurrentVersionPassesAlsoOfACompressedAnswer(string $tag): void
    {
        self::assertSame(204, $this->patch('/plants', $tag)->getStatusCode());
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['*'])]
    public function testAPatchThatNamesNoVersionIsAProblem(?string $tag): void
    {
        $response = $this->patch('/plants', $tag);

        self::assertSame(428, $response->getStatusCode());
        self::assertStringContainsString('"type":"if-match-missing"', (string) $response->getContent());
    }

    #[TestWith(['"2"'])]
    #[TestWith(['"4"'])]
    #[TestWith(['"2-gzip"'])]
    #[TestWith(['"3-other"'])]
    #[TestWith(['W/"3"'])]
    #[TestWith(['3'])]
    #[TestWith(['"3", "4"'])]
    #[TestWith(['"03"'])]
    public function testAPatchWithAnyOtherTagIsStale(string $tag): void
    {
        $response = $this->patch('/plants', $tag);

        self::assertSame(412, $response->getStatusCode());
        self::assertStringContainsString('"type":"version-stale"', (string) $response->getContent());
    }

    public function testAPatchThatSucceedsWithoutReadingItsVersionFails(): void
    {
        self::assertSame(500, $this->patch('/careless-plants', '"3"')->getStatusCode());
    }

    public function testOnlyAPatchExpectsAVersion(): void
    {
        $requests = new RequestStack([Request::create('/plants', 'PUT')]);

        $this->expectException(LogicException::class);

        new ExpectedVersion($requests)->get();
    }

    private function patch(string $path, ?string $tag): Response
    {
        $request = Request::create($path, 'PATCH');
        if (null !== $tag) {
            $request->headers->set(ConditionalRequests::HEADER, $tag);
        }
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }
}
