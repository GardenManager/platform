<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\OpenApi;

use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Components;
use ApiPlatform\OpenApi\Model\Info;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\Model\Reference;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\Model\Schema;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\OpenApi\OperationProblems;
use GardenManager\Platform\Api\OpenApi\ProblemResponsesOpenApiFactory;
use GardenManager\Platform\Api\Tests\Fixture\OpenApi\FixedProblems;
use GardenManager\Platform\Api\Tests\Fixture\OpenApi\PlantOperations;
use GardenManager\Platform\Api\Tests\Fixture\PlantNotFound;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProblemResponsesOpenApiFactory::class)]
final class ProblemResponsesOpenApiFactoryTest extends TestCase
{
    public function testDocumentsTheProblemsInPlaceOfTheErrorsOfApiPlatform(): void
    {
        $document = $this->document([DeclaredProblem::ofStatus(404), DeclaredProblem::ofStatus(429)]);
        $responses = $document->getPaths()->getPath('/v1/plants/{id}')?->getGet()?->getResponses() ?? [];
        $components = $document->getComponents();

        self::assertSame([200, 404, 429, 'default'], array_keys($responses));
        self::assertEquals(new Reference('#/components/responses/TooManyRequestsProblem'), $responses[429] ?? null);
        self::assertEquals(new Reference('#/components/responses/UnexpectedProblem'), $responses['default'] ?? null);

        $notFound = $responses[404] ?? null;
        self::assertInstanceOf(Response::class, $notFound);
        self::assertEquals(new ArrayObject(['application/problem+json' => ['schema' => [
            'oneOf' => [['$ref' => '#/components/schemas/NotFoundProblem'], ['$ref' => '#/components/schemas/PlantNotFoundProblem']],
            'discriminator' => ['propertyName' => 'type', 'mapping' => [
                'not-found' => '#/components/schemas/NotFoundProblem',
                'plant-not-found' => '#/components/schemas/PlantNotFoundProblem',
            ]],
        ]]]), $notFound->getContent());

        self::assertSame(['Plant', 'NotFoundProblem', 'PlantNotFoundProblem', 'Problem', 'TooManyRequestsProblem'], array_keys($components->getSchemas()?->getArrayCopy() ?? []));
        $shared = $components->getResponses()?->getArrayCopy() ?? [];
        self::assertSame(['TooManyRequestsProblem', 'UnexpectedProblem'], array_keys($shared));
        $tooMany = $shared['TooManyRequestsProblem'] ?? null;
        self::assertInstanceOf(Response::class, $tooMany);
        self::assertSame(['Retry-After'], array_keys($tooMany->getHeaders()?->getArrayCopy() ?? []));
    }

    public function testTheOrderOfTheSourcesChangesNothing(): void
    {
        $problems = [DeclaredProblem::ofStatus(404), DeclaredProblem::ofStatus(429)];

        self::assertEquals($this->document($problems), $this->document(array_reverse($problems)));
        self::assertSame(serialize($this->document($problems)), serialize($this->document(array_reverse($problems))));
    }

    /**
     * @param list<DeclaredProblem> $problems
     */
    private function document(array $problems): OpenApi
    {
        $factory = new class implements OpenApiFactoryInterface {
            public function __invoke(array $context = []): OpenApi
            {
                $content = static fn(string $schema): ArrayObject => new ArrayObject(['application/json' => new MediaType(new ArrayObject(['$ref' => '#/components/schemas/' . $schema]))]);
                $paths = new Paths();
                $paths->addPath('/v1/plants/{id}', new PathItem(get: new Operation(responses: [404 => new Response('Not found', $content('Error')), 200 => new Response('A plant', $content('Plant'))])));

                return new OpenApi(new Info('Plants', '1.0.0'), [], $paths, new Components(new ArrayObject(['Plant' => new Schema(), 'Error' => new Schema()])));
            }
        };

        return new ProblemResponsesOpenApiFactory(
            $factory,
            PlantOperations::of(['plant' => new Get(uriTemplate: '/plants/{id}', extraProperties: ['problems' => [PlantNotFound::class]]), 'undocumented' => new Get(uriTemplate: '/beds')]),
            new OperationProblems([new FixedProblems($problems)]),
        )();
    }
}
