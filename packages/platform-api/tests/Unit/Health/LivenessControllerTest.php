<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Health;

use GardenManager\Platform\Api\Health\LivenessController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LivenessController::class)]
final class LivenessControllerTest extends TestCase
{
    public function testPasses(): void
    {
        $response = new LivenessController()();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"pass"}', $response->getContent());
    }
}
