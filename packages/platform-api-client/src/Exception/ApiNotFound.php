<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

/**
 * 404: the API has no such resource.
 */
final class ApiNotFound extends ApiProblemException {}
