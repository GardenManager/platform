<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

/**
 * The values of the data of a NameAndKeyType form.
 */
final class Fields
{
    public static function name(mixed $data): string
    {
        $name = is_array($data) ? $data['name'] ?? null : null;

        return is_string($name) ? $name : '';
    }

    public static function idempotencyKey(mixed $data): string
    {
        $key = is_array($data) ? $data['idempotencyKey'] ?? null : null;

        return is_string($key) ? $key : '';
    }
}
