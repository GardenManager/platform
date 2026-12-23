<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Concurrency;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Platform\Api\Concurrency\EntityTag;
use GardenManager\Platform\Api\Concurrency\EntityTagProcessor;
use GardenManager\Platform\Api\Tests\Fixture\Concurrency\VersionedPlant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(EntityTag::class)]
#[CoversClass(EntityTagProcessor::class)]
final class EntityTagProcessorTest extends TestCase
{
    public function testTheAnswerWithAVersionedResourceHasItsTag(): void
    {
        self::assertSame('"7"', $this->answer(new VersionedPlant(7))->headers->get('ETag'));
        self::assertSame(7, EntityTag::version('"7"'));
    }

    public function testAnyOtherAnswerHasNone(): void
    {
        self::assertFalse($this->answer(new stdClass())->headers->has('ETag'));
        self::assertFalse($this->answer(null)->headers->has('ETag'));
    }

    private function answer(?object $resource): Response
    {
        $processor = new EntityTagProcessor(new class implements ProcessorInterface {
            public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response
            {
                return new Response('{}');
            }
        });
        $response = $processor->process('{}', new Get(), context: ['original_data' => $resource]);
        self::assertInstanceOf(Response::class, $response);

        return $response;
    }
}
