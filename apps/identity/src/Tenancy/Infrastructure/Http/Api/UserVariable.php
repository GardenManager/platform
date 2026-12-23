<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * The principal id of the user in the URL of an organization admin or of a member of a tenant, a group or a role.
 */
final class UserVariable
{
    /**
     * @param array<string, mixed> $uriVariables
     *
     * @throws NotFoundHttpException when the variable is not a UUID, so that no user can have it
     */
    public static function of(array $uriVariables): Uuid
    {
        $value = $uriVariables['userId'] ?? null;
        if (!is_string($value)) {
            throw new LogicException('The operation has no URI variable "userId".');
        }
        if (!Uuid::isValid($value, Uuid::FORMAT_RFC_4122)) {
            throw new NotFoundHttpException('The URI variable "userId" is not a UUID.');
        }

        return Uuid::fromString($value);
    }
}
