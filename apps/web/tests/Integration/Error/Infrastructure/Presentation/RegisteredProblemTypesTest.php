<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Error\Infrastructure\Presentation;

use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\ApiClient\Problem\Problem;
use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoApi;
use GardenManager\Web\Error\Application\Query\ApiFailures;
use GardenManager\Web\Error\Infrastructure\Presentation\RegisteredApiFailures;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The problem types that the modules of web register: each one once, which a duplicate breaks at the first failure
 * that web presents, inside the error handling.
 */
#[CoversClass(RegisteredApiFailures::class)]
final class RegisteredProblemTypesTest extends KernelTestCase
{
    public function testEveryModuleRegistersItsProblemTypesOnce(): void
    {
        $failures = self::getContainer()->get(ApiFailures::class);
        self::assertInstanceOf(ApiFailures::class, $failures);

        $presented = $failures->of(ApiProblemException::of('GET', 'https://demo.invalid/v1/plants', new Problem(404, DemoApi::PLANT_GONE, 'Plant gone')));

        self::assertTrue($presented->registered);
    }
}
