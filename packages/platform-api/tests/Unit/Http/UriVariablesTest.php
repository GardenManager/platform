<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Http;

use GardenManager\Platform\Api\Http\UriVariables;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Ulid;

#[CoversClass(UriVariables::class)]
final class UriVariablesTest extends TestCase
{
    public function testReadsAUlid(): void
    {
        $id = new Ulid();

        self::assertFalse(UriVariables::ulid(['id' => (string) $id], 'id')->equals($id));
    }

    public function testAValueThatIsNotAUlidIsNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);
        UriVariables::ulid(['id' => '42'], 'id');
    }

    public function testAMissingVariableIsAProgrammingError(): void
    {
        $this->expectException(LogicException::class);
        UriVariables::ulid([], 'tenantId');
    }
}
