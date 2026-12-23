<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\OpenApi;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\OpenApi\ValidatedClasses;
use GardenManager\Platform\Cqrs\OpenApi\MessageProblems;
use GardenManager\Platform\Cqrs\OpenApi\OperationMessages;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\CountProbesQuery;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\RecordProbeCommand;
use GardenManager\Platform\Cqrs\Tests\Fixture\OpenApi\CountProbesProvider;
use GardenManager\Platform\Cqrs\Tests\Fixture\OpenApi\RecordProbeProcessor;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Validator\Validation;

#[CoversClass(MessageProblems::class)]
#[CoversClass(OperationMessages::class)]
final class MessageProblemsTest extends TestCase
{
    public function testFindsTheMessagesThatTheProviderAndTheProcessorImport(): void
    {
        $messages = new OperationMessages();
        $record = new ApiOperation('record', 'POST', '/v1/probes', [CountProbesProvider::class, RecordProbeProcessor::class]);
        $count = new ApiOperation('count', 'GET', '/v1/probes', [CountProbesProvider::class]);

        self::assertSame([CountProbesQuery::class, CountProbesQuery::class, RecordProbeCommand::class], $messages->of($record));
        self::assertTrue($messages->requirePermission($record));
        self::assertFalse($messages->requirePermission($count));
        self::assertSame([], $messages->of(new ApiOperation('none', 'GET', '/v1/probes')));
    }

    public function testRefusesAnOperationWhoseMessagesItCannotFind(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The operation "count" dispatches no command and no query');

        new OperationMessages()->of(new ApiOperation('count', 'GET', '/v1/probes', [ValidatedClasses::class]));
    }

    /**
     * @param list<string> $types
     */
    #[DataProvider('operations')]
    public function testDerivesTheProblemsOfTheMessages(ApiOperation $operation, array $types): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $problems = new MessageProblems(new OperationMessages(), new ValidatedClasses($validator))->problems($operation);

        self::assertSame($types, array_map(static fn(DeclaredProblem $problem): string => $problem->type, [...$problems]));
    }

    /**
     * @return iterable<string, array{ApiOperation, list<string>}>
     */
    public static function operations(): iterable
    {
        yield 'no permission' => [new ApiOperation('count', 'GET', '/v1/probes', [CountProbesProvider::class], stdClass::class), ['unauthenticated']];
        yield 'a permission and a validated message' => [new ApiOperation('record', 'POST', '/v1/probes', [RecordProbeProcessor::class], stdClass::class), ['unauthenticated', 'permission-denied', 'validation-failed']];
        yield 'nothing of the client in the message' => [new ApiOperation('record', 'POST', '/v1/probes', [RecordProbeProcessor::class]), ['unauthenticated', 'permission-denied']];
    }
}
