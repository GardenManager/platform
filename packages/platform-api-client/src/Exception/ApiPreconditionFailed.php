<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

/**
 * 412: the resource changed since it was read with the ETag that the request sent.
 */
final class ApiPreconditionFailed extends ApiProblemException {}
