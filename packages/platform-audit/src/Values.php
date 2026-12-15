<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use LogicException;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Ulid;

/**
 * The JSON values of an audit event: a ULID in its canonical form, any other UID in its RFC 4122 form, a date or time
 * as its Doctrine type stores it, any other point in time in RFC 3339 in UTC, a backed enum by its value, a list or
 * map value by value, and scalars and null as they are.
 */
final class Values
{
    public static function of(mixed $value, ?string $type = null): mixed
    {
        return match (true) {
            null === $value, is_bool($value), is_int($value), is_float($value), is_string($value) => $value,
            $value instanceof Ulid => $value->toBase32(),
            $value instanceof AbstractUid => $value->toRfc4122(),
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => match ($type) {
                'date', Types::DATE_IMMUTABLE => $value->format('Y-m-d'),
                'time', Types::TIME_IMMUTABLE => $value->format('H:i:s'),
                default => DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format(DATE_RFC3339),
            },
            is_array($value) => array_map(static fn(mixed $item): mixed => self::of($item), $value),
            default => throw new LogicException(sprintf('An audit event cannot record a value of type %s; exclude or mask its property.', get_debug_type($value))),
        };
    }
}
