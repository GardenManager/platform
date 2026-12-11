<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

/**
 * 422: the API refused the input; the violations name the properties.
 */
final class ApiValidationFailed extends ApiProblemException {}
