<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Health;

use GardenManager\Platform\Api\Health\ReadinessController;
use GardenManager\Platform\Api\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Api\Tests\Fixture\StaticCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

#[CoversClass(ReadinessController::class)]
final class ReadinessControllerTest extends TestCase
{
    public function testPassesWhenEveryCheckPasses(): void
    {
        $response = new ReadinessController([new StaticCheck('database'), new StaticCheck('redis')])();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"pass","checks":{"database":"pass","redis":"pass"}}', $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testFailsWithServiceUnavailableAndLogsWhenACheckFails(): void
    {
        $logger = new RecordingLogger();

        $response = new ReadinessController([new StaticCheck('database'), new StaticCheck('redis', false)], $logger)();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('{"status":"fail","checks":{"database":"pass","redis":"fail"}}', $response->getContent());
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level'] ?? null);
        self::assertSame('redis', $logger->records[0]['context']['check'] ?? null);
    }

    public function testPassesWithoutChecks(): void
    {
        self::assertSame('{"status":"pass","checks":{}}', new ReadinessController([])()->getContent());
    }
}
