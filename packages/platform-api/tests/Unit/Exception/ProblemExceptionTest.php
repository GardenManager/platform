<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use GardenManager\Platform\Api\Tests\Fixture\PlantNotFound;
use GardenManager\Platform\Api\Tests\Fixture\SentenceTypedProblem;
use GardenManager\Platform\Api\Tests\Fixture\ServerSideProblem;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ProblemException::class)]
final class ProblemExceptionTest extends TestCase
{
    public function testCarriesTheDetailAsMessageAndTheContextApart(): void
    {
        $previous = new RuntimeException('cause');
        $problem = new PlantNotFound('Plant 7 does not exist.', ['plant' => 7], $previous);

        self::assertSame('Plant 7 does not exist.', $problem->getMessage());
        self::assertSame(['plant' => 7], $problem->context());
        self::assertSame($previous, $problem->getPrevious());
        self::assertSame([[], [], null], [$problem->extensions(), $problem->extensionSchema(), $problem->retryAfter()]);
    }

    public function testRefusesAStatusOutsideTheClientErrors(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('503');
        new ServerSideProblem('Down.');
    }

    public function testRefusesATypeThatIsNotASlug(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('Plant Not Found');
        new SentenceTypedProblem('Missing.');
    }
}
