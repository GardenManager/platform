<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Http;

use GardenManager\Platform\Api\Testing\OpenApiProblems;
use GardenManager\Platform\Api\Testing\UndeclaredProblemListener;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every operation of the exported OpenAPI document declares the problems of the shared packages, and every request of
 * the tests fails for a problem that its operation does not declare.
 */
#[CoversNothing]
final class DeclaredProblemsTest extends KernelTestCase
{
    /** The operations whose messages require no permission. */
    private const array WITHOUT_PERMISSION = [];

    public function testEveryOperationDeclaresTheSharedProblems(): void
    {
        $problems = OpenApiProblems::export(self::bootKernel());

        self::assertNotSame([], $problems->all());
        self::assertSame([], $problems->violations());
    }

    public function testEveryOtherOperationDeclaresThatThePermissionIsDenied(): void
    {
        self::assertSame(self::WITHOUT_PERMISSION, OpenApiProblems::export(self::bootKernel())->without('permission-denied'));
    }

    public function testTheProblemsOfTheTestsAreChecked(): void
    {
        self::bootKernel();

        self::assertTrue(self::getContainer()->has(UndeclaredProblemListener::class));
    }
}
