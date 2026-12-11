<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

/**
 * A 5xx problem, such as internal-server-error.
 */
final class ApiServerError extends ApiProblemException {}
