<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

/**
 * 403: the API refused the principal.
 */
final class ApiForbidden extends ApiProblemException {}
