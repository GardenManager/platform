<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Exception;

use GardenManager\Platform\Authz\TupleKey;
use RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * A permission check, or a batch of checks of one principal on one object, that OpenFGA refused, such as one of a
 * relation the model does not define, which the same check meets again and which denies: a request answers 500.
 */
final class PermissionCheckFailed extends RuntimeException implements UnrecoverableExceptionInterface
{
    /**
     * @param non-empty-list<TupleKey> $checks of one user on one object
     */
    public function __construct(array $checks, OpenFgaRequestRefused $previous)
    {
        $check = $checks[0];
        $question = 1 === count($checks)
            ? sprintf('Whether %s holds %s on %s', $check->user, $check->relation, $check->object)
            : sprintf('Which of %s %s holds on %s', implode(', ', array_map(static fn(TupleKey $check): string => $check->relation, $checks)), $check->user, $check->object);

        parent::__construct(sprintf('%s cannot be checked: %s', $question, $previous->getMessage()), 0, $previous);
    }
}
