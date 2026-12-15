<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\Example\Application\Query;

use GardenManager\Audit\Example\Application\Query\GetExampleQuery;
use GardenManager\Audit\Example\Application\Query\GetExampleQueryHandler;
use GardenManager\Audit\Example\Application\View\ExampleView;
use GardenManager\Audit\Example\Domain\Entity\Example;
use GardenManager\Audit\Example\Domain\Exception\ExampleNotFound;
use GardenManager\Audit\Tests\Fixture\Example\InMemoryExampleRepository;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(GetExampleQueryHandler::class)]
final class GetExampleQueryHandlerTest extends TestCase
{
    public function testReturnsTheViewOfTheExample(): void
    {
        $examples = new InMemoryExampleRepository();
        $example = new Example(new Ulid(), new Ulid(), 'Rose bed');
        $examples->add($example);

        $view = new GetExampleQueryHandler($examples)(new GetExampleQuery(Principal::user(Uuid::v4()), $example->tenantId(), $example->id()));

        self::assertEquals(new ExampleView($example->id(), $example->tenantId(), 'Rose bed'), $view);
    }

    public function testAnExampleOfAnotherTenantIsNotFound(): void
    {
        $examples = new InMemoryExampleRepository();
        $example = new Example(new Ulid(), new Ulid(), 'Rose bed');
        $examples->add($example);

        $this->expectException(ExampleNotFound::class);
        new GetExampleQueryHandler($examples)(new GetExampleQuery(Principal::user(Uuid::v4()), new Ulid(), $example->id()));
    }
}
