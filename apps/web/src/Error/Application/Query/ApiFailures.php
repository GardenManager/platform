<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Error\Application\View\ApiFailure;

/**
 * The one place that decides how web presents a failed call of a service API: by the problem type a module registered,
 * else by the status. A 422 shows as form errors, another 4xx as a toast, and a 403, a 404, an error of the API and a
 * failure of the transport as an error page; the text is the module's, else a generic one.
 */
interface ApiFailures
{
    public function of(ApiException $failure): ApiFailure;
}
