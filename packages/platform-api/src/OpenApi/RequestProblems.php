<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\OpenApi;

use GardenManager\Platform\Api\Concurrency\IfMatchMissing;
use GardenManager\Platform\Api\Exception\VersionStale;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeyInProgress;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeyMissing;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeyReused;
use GardenManager\Platform\Api\Idempotency\InvalidIdempotencyKey;
use GardenManager\Platform\Api\Idempotency\KeyedRoutes;
use GardenManager\Platform\Api\Pagination\InvalidCursor;

/**
 * The problems of the request itself: its path, its Accept, its body, its parameters and the headers of a write.
 */
final readonly class RequestProblems implements ProblemSource
{
    /** The query parameter with the cursor of a list. */
    public const string CURSOR = 'cursor';

    public function __construct(
        private KeyedRoutes $keyed,
        private ValidatedClasses $validated,
    ) {}

    public function problems(ApiOperation $operation): iterable
    {
        yield DeclaredProblem::ofStatus(406);
        if (str_contains($operation->path, '{')) {
            // An identifier of another form than the route takes.
            yield DeclaredProblem::ofStatus(404);
        }
        if (null !== $operation->input) {
            yield DeclaredProblem::ofStatus(400);
            yield DeclaredProblem::ofStatus(415);
        }
        if ($operation->validated || null !== $operation->input && $this->validated->has($operation->input)) {
            yield DeclaredProblem::validationFailed();
        }
        if (in_array(self::CURSOR, $operation->parameters, true)) {
            yield DeclaredProblem::of(InvalidCursor::class);
        }
        if ($this->keyed->needKey($operation->method, $operation->route)) {
            yield DeclaredProblem::of(IdempotencyKeyMissing::class);
            yield DeclaredProblem::of(InvalidIdempotencyKey::class);
            yield DeclaredProblem::of(IdempotencyKeyReused::class);
            yield DeclaredProblem::of(IdempotencyKeyInProgress::class);
        }
        if ('PATCH' === $operation->method) {
            yield DeclaredProblem::of(IfMatchMissing::class);
            yield DeclaredProblem::of(VersionStale::class);
        }
    }
}
