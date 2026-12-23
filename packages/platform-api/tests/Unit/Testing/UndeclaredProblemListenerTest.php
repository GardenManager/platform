<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Testing;

use ApiPlatform\Metadata\Get;
use GardenManager\Platform\Api\Http\Problem;
use GardenManager\Platform\Api\OpenApi\OperationProblems;
use GardenManager\Platform\Api\Testing\UndeclaredProblemListener;
use GardenManager\Platform\Api\Tests\Fixture\OpenApi\PlantOperations;
use GardenManager\Platform\Api\Tests\Fixture\PlantLimitReached;
use GardenManager\Platform\Api\Tests\Fixture\PlantNotFound;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(UndeclaredProblemListener::class)]
final class UndeclaredProblemListenerTest extends TestCase
{
    #[DataProvider('declared')]
    public function testPassesWhatTheOperationDeclares(string $route, Response $response): void
    {
        self::assertNull($this->refusal($route, $response));
    }

    /**
     * @return iterable<string, array{string, Response}>
     */
    public static function declared(): iterable
    {
        yield 'a success' => ['plant', new Response('{}')];
        yield 'a problem of the module' => ['plant', self::plantNotFound()];
        yield 'a problem with its header' => ['plant', Problem::forStatus(429, headers: ['Retry-After' => '5'])->toResponse()];
        yield 'a problem with its member' => ['plant', new Problem(429, 'plant-limit-reached', 'Plant limit reached', extensions: ['plantId' => '7'], headers: ['Retry-After' => '5'])->toResponse()];
        yield 'an unexpected failure' => ['plant', Problem::forStatus(500)->toResponse()];
        yield 'another route' => ['health', Problem::forStatus(503)->toResponse()];
        yield 'no route' => ['', Problem::forStatus(404)->toResponse()];
    }

    #[DataProvider('undeclared')]
    public function testRefusesAnyOtherProblem(Response $response, string $message): void
    {
        self::assertStringContainsString($message, (string) $this->refusal('plant', $response));
    }

    /**
     * @return iterable<string, array{Response, string}>
     */
    public static function undeclared(): iterable
    {
        yield 'a type' => [Problem::forStatus(404)->toResponse(), '"plant" answered the problem "not-found" with the status 404'];
        yield 'a status' => [new Problem(410, 'plant-not-found', self::title())->toResponse(), 'with the status 410'];
        yield 'a title' => [new Problem(404, 'plant-not-found', 'Gone')->toResponse(), '"plant-not-found"'];
        yield 'a 503' => [Problem::forStatus(503)->toResponse(), '"service-unavailable"'];
        yield 'no problem document' => [new Response('Not found', 404), 'the problem ""'];
        yield 'a missing header' => [Problem::forStatus(429)->toResponse(), 'without the header Retry-After'];
        yield 'a missing member' => [new Problem(429, 'plant-limit-reached', 'Plant limit reached', headers: ['Retry-After' => '5'])->toResponse(), 'without the member plantId'];
    }

    private static function title(): string
    {
        return new PlantNotFound('No plant.')->title();
    }

    private static function plantNotFound(): Response
    {
        return new Problem(404, 'plant-not-found', self::title())->toResponse();
    }

    private function refusal(string $route, Response $response): ?string
    {
        $request = new Request(attributes: ['_route' => $route]);
        $operations = PlantOperations::of(['plant' => new Get(uriTemplate: '/plants/{id}', extraProperties: ['problems' => [PlantNotFound::class, PlantLimitReached::class, 429]])]);

        try {
            new UndeclaredProblemListener($operations, new OperationProblems([]))(new TerminateEvent(self::createStub(HttpKernelInterface::class), $request, $response));
        } catch (LogicException $refusal) {
            return $refusal->getMessage();
        }

        return null;
    }
}
