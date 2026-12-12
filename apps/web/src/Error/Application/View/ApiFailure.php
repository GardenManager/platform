<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Application\View;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * How web presents a failed call of a service API.
 */
final readonly class ApiFailure
{
    /**
     * @param int  $status     the status of the error page when the failure shows as a page: 403 or 404 for those
     *                         answers, 502 for an error of the API, 503 when it was not reached, 504 when it did not
     *                         answer in time, and 500 for any other answer
     * @param bool $registered whether a module registered the type of the problem, whose text $message then is
     */
    public function __construct(
        public Presentation $presentation,
        public int $status,
        public TranslatableInterface $message,
        public bool $registered,
    ) {}
}
