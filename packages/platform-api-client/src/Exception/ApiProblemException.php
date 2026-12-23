<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

use GardenManager\Platform\ApiClient\Problem\Problem;
use GardenManager\Platform\ApiClient\Problem\Violation;

/**
 * A service API answered with a problem: the class follows the status, the problem keeps the type for a finer
 * distinction, the title, the detail and the violations.
 */
abstract class ApiProblemException extends ApiException
{
    final public function __construct(
        string $method,
        string $url,
        public readonly Problem $problem,
    ) {
        parent::__construct(
            sprintf('%s %s answered %d %s: %s', $method, $url, $problem->status, $problem->type, $problem->detail ?? $problem->title),
            $method,
            $url,
        );
    }

    /**
     * The exception of a problem by its status: 401, 403, 404, 412 and 422 have their own, any other 4xx is an
     * ApiClientError and any other status an ApiServerError.
     */
    public static function of(string $method, string $url, Problem $problem): self
    {
        return match (true) {
            401 === $problem->status => new ApiUnauthenticated($method, $url, $problem),
            403 === $problem->status => new ApiForbidden($method, $url, $problem),
            404 === $problem->status => new ApiNotFound($method, $url, $problem),
            412 === $problem->status => new ApiPreconditionFailed($method, $url, $problem),
            422 === $problem->status => new ApiValidationFailed($method, $url, $problem),
            $problem->status >= 400 && $problem->status < 500 => new ApiClientError($method, $url, $problem),
            default => new ApiServerError($method, $url, $problem),
        };
    }

    public function type(): string
    {
        return $this->problem->type;
    }

    public function status(): int
    {
        return $this->problem->status;
    }

    public function title(): string
    {
        return $this->problem->title;
    }

    public function detail(): ?string
    {
        return $this->problem->detail;
    }

    /**
     * @return list<Violation>
     */
    public function violations(): array
    {
        return $this->problem->violations;
    }
}
