<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Unit\Example\Application\Command;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Skeleton\Example\Application\Command\CreateExampleCommand;
use GardenManager\Skeleton\Example\Application\Command\CreateExampleCommandHandler;
use GardenManager\Skeleton\Tests\Fixture\Example\InMemoryExampleRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(CreateExampleCommandHandler::class)]
final class CreateExampleCommandHandlerTest extends TestCase
{
    public function testAddsTheExampleToItsTenant(): void
    {
        $examples = new InMemoryExampleRepository();
        $tenantId = new Ulid();
        $exampleId = new Ulid();

        new CreateExampleCommandHandler($examples)(new CreateExampleCommand(Principal::user(Uuid::v4()), $tenantId, $exampleId, 'Rose bed'));

        self::assertSame('Rose bed', $examples->get($tenantId, $exampleId)->name());
    }
}
