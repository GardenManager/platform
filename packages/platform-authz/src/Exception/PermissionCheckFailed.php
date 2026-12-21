<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Exception;

use GardenManager\Platform\Authz\TupleKey;
use RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * A permission check that OpenFGA refused, such as one of a relation the model does not define, which the same check
 * meets again and which denies: a request answers 500.
 */
final class PermissionCheckFailed extends RuntimeException implements UnrecoverableExceptionInterface
{
    public function __construct(TupleKey $check, OpenFgaRequestRefused $previous)
    {
        parent::__construct(sprintf('Whether %s holds %s on %s cannot be checked: %s', $check->user, $check->relation, $check->object, $previous->getMessage()), 0, $previous);
    }
}
