<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Error\Infrastructure\Presentation;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Platform\ApiClient\Problem\Problem;
use GardenManager\Web\Error\Application\Query\ProblemTypes;
use GardenManager\Web\Error\Application\View\ApiFailure;
use GardenManager\Web\Error\Application\View\Presentation;
use GardenManager\Web\Error\Application\View\ProblemType;
use GardenManager\Web\Error\Infrastructure\Presentation\ErrorTexts;
use GardenManager\Web\Error\Infrastructure\Presentation\RegisteredApiFailures;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Translation\TranslatableMessage;

#[CoversClass(RegisteredApiFailures::class)]
#[CoversClass(ErrorTexts::class)]
#[CoversClass(ApiFailure::class)]
#[CoversClass(ProblemType::class)]
final class RegisteredApiFailuresTest extends TestCase
{
    private const string URL = 'https://api.test/identity/v1/me';

    /**
     * @return iterable<string, array{ApiException, Presentation, int, string, string}>
     */
    public static function failuresOfUnknownTypes(): iterable
    {
        yield '422' => [self::problem(422, 'validation-failed'), Presentation::FormErrors, 500, 'common', 'validation.refused'];
        yield '409' => [self::problem(409, 'plant-moved'), Presentation::Toast, 500, 'error', 'toast.failed'];
        yield '400' => [self::problem(400, 'bad-request'), Presentation::Toast, 500, 'error', 'toast.failed'];
        yield '429' => [self::problem(429, 'too-many-requests'), Presentation::Toast, 500, 'error', 'toast.failed'];
        yield '403' => [self::problem(403, 'forbidden'), Presentation::ErrorPage, 403, 'error', 'forbidden.description'];
        yield '404' => [self::problem(404, 'not-found'), Presentation::ErrorPage, 404, 'error', 'not_found.description'];
        yield '401 the login did not restart' => [self::problem(401, 'unauthenticated'), Presentation::ErrorPage, 500, 'error', 'server_error.description'];
        yield '500' => [self::problem(500, 'internal-server-error'), Presentation::ErrorPage, 502, 'error', 'server_error.description'];
        yield '503' => [self::problem(503, 'service-unavailable'), Presentation::ErrorPage, 502, 'error', 'server_error.description'];
        yield 'an error without a problem' => [ApiTransportFailed::unexpectedResponse('GET', self::URL, 502, 'without a problem document'), Presentation::ErrorPage, 502, 'error', 'server_error.description'];
        yield 'a success without a JSON object' => [ApiTransportFailed::unexpectedResponse('GET', self::URL, 200, 'with a body that is not a JSON object'), Presentation::ErrorPage, 502, 'error', 'server_error.description'];
        yield 'an idle timeout' => [ApiTransportFailed::transport('GET', self::URL, new TimeoutException('Idle timeout reached for "' . self::URL . '".')), Presentation::ErrorPage, 504, 'error', 'server_error.description'];
        yield 'the maximum duration' => [ApiTransportFailed::transport('GET', self::URL, new TransportException('Max duration was reached for "' . self::URL . '".')), Presentation::ErrorPage, 504, 'error', 'server_error.description'];
        yield 'no connection' => [ApiTransportFailed::transport('GET', self::URL, new TransportException('Could not resolve host: api.test')), Presentation::ErrorPage, 503, 'error', 'server_error.description'];
    }

    #[DataProvider('failuresOfUnknownTypes')]
    public function testAFailureOfAnUnknownTypeIsPresentedByItsStatusWithAGenericText(ApiException $failure, Presentation $presentation, int $status, string $domain, string $key): void
    {
        $presented = new RegisteredApiFailures([self::module(new ProblemType('plant-gone', self::text('plant.gone')))])->of($failure);

        self::assertSame($presentation, $presented->presentation);
        self::assertSame($status, $presented->status);
        self::assertEquals(new TranslatableMessage($key, domain: $domain), $presented->message);
        self::assertFalse($presented->registered);
    }

    public function testARegisteredTypeHasTheTextOfItsModuleAndThePresentationOfItsStatus(): void
    {
        $failures = new RegisteredApiFailures([
            self::module(new ProblemType('plant-gone', self::text('plant.gone'))),
            self::module(new ProblemType('bed-resting', self::text('bed.resting')), new ProblemType('plant-limit', self::text('plant.limit'))),
        ]);

        $gone = $failures->of(self::problem(404, 'plant-gone'));
        $resting = $failures->of(self::problem(409, 'bed-resting'));
        $limit = $failures->of(self::problem(422, 'plant-limit'));

        self::assertEquals(new ApiFailure(Presentation::ErrorPage, 404, self::text('plant.gone'), true), $gone);
        self::assertEquals(new ApiFailure(Presentation::Toast, 500, self::text('bed.resting'), true), $resting);
        self::assertEquals(new ApiFailure(Presentation::FormErrors, 500, self::text('plant.limit'), true), $limit);
    }

    public function testARegisteredPresentationTakesThePlaceOfTheRuleOfTheStatus(): void
    {
        $failures = new RegisteredApiFailures([self::module(
            new ProblemType('season-closed', self::text('season.closed'), Presentation::ErrorPage),
            new ProblemType('plant-locked', self::text('plant.locked'), Presentation::Toast),
            new ProblemType('zone-unknown', self::text('zone.unknown'), Presentation::FormErrors),
        )]);

        self::assertEquals(new ApiFailure(Presentation::ErrorPage, 500, self::text('season.closed'), true), $failures->of(self::problem(409, 'season-closed')));
        self::assertEquals(new ApiFailure(Presentation::Toast, 403, self::text('plant.locked'), true), $failures->of(self::problem(403, 'plant-locked')));
        self::assertEquals(new ApiFailure(Presentation::FormErrors, 404, self::text('zone.unknown'), true), $failures->of(self::problem(404, 'zone-unknown')));
    }

    public function testATextMayBeMadeOfTheProblem(): void
    {
        $failures = new RegisteredApiFailures([self::module(new ProblemType('plant-limit', static fn(Problem $problem): TranslatableMessage => new TranslatableMessage('plant.limit', ['seconds' => $problem->retryAfter], 'garden')))]);

        $presented = $failures->of(ApiProblemException::of('POST', self::URL, new Problem(429, 'plant-limit', 'Title', retryAfter: 60)));

        self::assertEquals(new ApiFailure(Presentation::Toast, 500, new TranslatableMessage('plant.limit', ['seconds' => 60], 'garden'), true), $presented);
    }

    public function testATypeThatTwoModulesRegisterIsAnError(): void
    {
        $failures = new RegisteredApiFailures([
            self::module(new ProblemType('plant-gone', self::text('plant.gone'))),
            self::module(new ProblemType('plant-gone', self::text('plant.removed'))),
        ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The problem type "plant-gone" is registered twice.');

        $failures->of(self::problem(404, 'not-found'));
    }

    private static function problem(int $status, string $type): ApiProblemException
    {
        return ApiProblemException::of('GET', self::URL, new Problem($status, $type, 'Title'));
    }

    private static function text(string $key): TranslatableMessage
    {
        return new TranslatableMessage($key, domain: 'garden');
    }

    private static function module(ProblemType ...$types): ProblemTypes
    {
        return new readonly class (array_values($types)) implements ProblemTypes {
            /**
             * @param list<ProblemType> $types
             */
            public function __construct(
                private array $types,
            ) {}

            public function problemTypes(): iterable
            {
                return $this->types;
            }
        };
    }
}
