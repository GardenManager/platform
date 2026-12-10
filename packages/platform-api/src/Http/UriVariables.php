<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Http;

use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Ulid;

/**
 * Reads the URI variables that API Platform passes to a provider or processor.
 */
final class UriVariables
{
    /**
     * @param array<string, mixed> $uriVariables
     *
     * @throws NotFoundHttpException when the variable is not a ULID, so that no resource can have it
     */
    public static function ulid(array $uriVariables, string $name): Ulid
    {
        $value = $uriVariables[$name] ?? null;
        if (!is_string($value)) {
            throw new LogicException(sprintf('The operation has no URI variable "%s".', $name));
        }
        if (!Ulid::isValid($value, Ulid::FORMAT_BASE_32)) {
            throw new NotFoundHttpException(sprintf('The URI variable "%s" is not a ULID.', $name));
        }

        return Ulid::fromString($value);
    }
}
