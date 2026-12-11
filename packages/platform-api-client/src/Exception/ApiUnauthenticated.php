<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

/**
 * 401: the API refused the request without a valid access token, such as an expired one.
 */
final class ApiUnauthenticated extends ApiProblemException {}
