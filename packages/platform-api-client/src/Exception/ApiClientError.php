<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

/**
 * Any other 4xx problem, such as 409.
 */
final class ApiClientError extends ApiProblemException {}
