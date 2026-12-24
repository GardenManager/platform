<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Http;

use ApiPlatform\Validator\Exception\ValidationException;
use GardenManager\Platform\Api\Http\Problem;
use GardenManager\Platform\Api\Http\ProblemDetailsListener;
use GardenManager\Platform\Api\Tests\Fixture\PlantLimitReached;
use GardenManager\Platform\Api\Tests\Fixture\PlantNotFound;
use GardenManager\Platform\Api\Tests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\ValidationFailedException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException as ValueValidationFailed;
use Throwable;

#[CoversClass(ProblemDetailsListener::class)]
final class ProblemDetailsListenerTest extends TestCase
{
    public function testAProblemExceptionKeepsItsTypeAndShowsItsMessage(): void
    {
        $problem = new ProblemDetailsListener(false)->problem(new PlantNotFound('Plant 7 does not exist.', ['plant' => 7]));

        self::assertEquals(new Problem(404, 'plant-not-found', 'Plant not found', 'Plant 7 does not exist.'), $problem);
    }

    public function testAProblemExceptionAddsItsMembersAndTheTimeOfTheNextAttempt(): void
    {
        $response = new ProblemDetailsListener(false)->problem(new PlantLimitReached('Too many plants.'))->toResponse();

        self::assertSame('{"type":"plant-limit-reached","title":"Plant limit reached","status":429,"detail":"Too many plants.","plantId":"7"}', $response->getContent());
        self::assertSame('60', $response->headers->get('Retry-After'));
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function failedValidations(): iterable
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('This value should not be blank.', null, [], null, 'name', '', code: 'c1051bb4-d103-4f74-8988-acbcafc7fdc3'),
        ]);

        yield 'message' => [new ValidationFailedException(new stdClass(), $violations, new Envelope(new stdClass()))];
        yield 'value' => [new ValueValidationFailed('', $violations)];
        yield 'API Platform resource' => [new ValidationException($violations)];
    }

    #[DataProvider('failedValidations')]
    public function testAFailedValidationListsTheViolations(Throwable $exception): void
    {
        $problem = new ProblemDetailsListener(false)->problem($exception);

        self::assertSame([422, 'validation-failed', null], [$problem->status, $problem->type, $problem->detail]);
        self::assertSame(
            ['violations' => [['propertyPath' => 'name', 'code' => 'c1051bb4-d103-4f74-8988-acbcafc7fdc3', 'message' => 'This value should not be blank.']]],
            $problem->extensions,
        );
    }

    public function testAnHttpExceptionKeepsItsStatusAndHeaders(): void
    {
        $problem = new ProblemDetailsListener(false)->problem(new MethodNotAllowedHttpException(['GET'], 'Only GET.'));

        self::assertSame([405, 'method-not-allowed', ['Allow' => 'GET']], [$problem->status, $problem->type, $problem->headers]);
    }

    public function testTheMessageOfAnyOtherExceptionReachesTheClientOnlyInDebugMode(): void
    {
        $exception = new NotFoundHttpException('No route found for "GET /v1/nothing".');

        self::assertNull(new ProblemDetailsListener(false)->problem($exception)->detail);
        self::assertSame('No route found for "GET /v1/nothing".', new ProblemDetailsListener(true)->problem($exception)->detail);
    }

    public function testAnUnknownExceptionIsAnInternalServerError(): void
    {
        $problem = new ProblemDetailsListener(false)->problem(new RuntimeException('Secret internals.'));

        self::assertEquals(Problem::forStatus(500), $problem);
    }

    public function testAMappedExceptionGetsItsStatus(): void
    {
        $listener = new ProblemDetailsListener(false, [NotEncodableValueException::class => 400]);

        self::assertSame('bad-request', $listener->problem(new NotEncodableValueException('Syntax error'))->type);
    }

    public function testAProblemExceptionIsAnsweredEarlyAndLoggedWithItsContext(): void
    {
        $logger = new RecordingLogger();
        $exception = new PlantNotFound('Plant 7 does not exist.', ['plant' => 7]);
        $event = new ExceptionEvent(self::createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $exception);

        new ProblemDetailsListener(false, logger: $logger)->onProblemException($event);

        self::assertSame(404, $event->getResponse()?->getStatusCode());
        self::assertSame(
            [['level' => LogLevel::WARNING, 'message' => 'Plant 7 does not exist.', 'context' => ['exception' => $exception, 'problem_type' => 'plant-not-found', 'plant' => 7]]],
            $logger->records,
        );
    }

    public function testKeepsAPlaceholderOfAClientOutOfTheLogMessageOnly(): void
    {
        $logger = new RecordingLogger();
        $event = new ExceptionEvent(self::createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, new PlantNotFound('No plant is named {exception}.'));

        new ProblemDetailsListener(false, logger: $logger)->onProblemException($event);

        self::assertSame(['No plant is named { exception }.'], array_column($logger->records, 'message'));
        self::assertStringContainsString('No plant is named {exception}.', (string) $event->getResponse()?->getContent());
    }

    public function testLeavesAnyOtherExceptionToTheLaterListener(): void
    {
        $event = new ExceptionEvent(self::createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, new NotFoundHttpException());

        new ProblemDetailsListener(false)->onProblemException($event);

        self::assertNull($event->getResponse());
    }

    public function testSetsTheResponseOfTheEvent(): void
    {
        $event = new ExceptionEvent(self::createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, new NotFoundHttpException());

        new ProblemDetailsListener(false)($event);

        self::assertSame(404, $event->getResponse()?->getStatusCode());
        self::assertSame(Problem::CONTENT_TYPE, $event->getResponse()->headers->get('Content-Type'));
    }
}
