<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Exception;

use GardenManager\Platform\Authz\TupleKey;
use RuntimeException;

/**
 * A permission check that OpenFGA could not answer, which denies: a request answers 503.
 */
final class PermissionCheckUnavailable extends RuntimeException
{
    public function __construct(TupleKey $check, OpenFgaUnavailable $previous)
    {
        parent::__construct(sprintf('Whether %s holds %s on %s is unknown: %s', $check->user, $check->relation, $check->object, $previous->getMessage()), 0, $previous);
    }
}
