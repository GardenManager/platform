<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Console;

use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionPolicy;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionRetention;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The partition policy of the settings AUDIT_PARTITIONS_AHEAD_MONTHS and AUDIT_RETENTION_MONTHS, which have no default.
 */
final readonly class PartitionSettings
{
    public const string AHEAD_VARIABLE = 'AUDIT_PARTITIONS_AHEAD_MONTHS';
    public const string RETENTION_VARIABLE = 'AUDIT_RETENTION_MONTHS';

    public function __construct(
        #[Autowire(env: 'default::' . self::AHEAD_VARIABLE)]
        private ?string $monthsAhead,
        #[Autowire(env: 'default::' . self::RETENTION_VARIABLE)]
        private ?string $retention,
    ) {}

    /**
     * @param string|null $monthsAhead the value of --months-ahead, which replaces the setting
     *
     * @throws InvalidArgumentException naming the setting that is missing or no whole number of months in its range
     */
    public function policy(?string $monthsAhead = null): PartitionPolicy
    {
        $retention = new PartitionRetention(self::months(self::RETENTION_VARIABLE, $this->retention, null, 'Set ' . self::RETENTION_VARIABLE . '.'));
        $missing = sprintf('Set %s or pass --months-ahead.', self::AHEAD_VARIABLE);

        return new PartitionPolicy(
            null === $monthsAhead
                ? self::months(self::AHEAD_VARIABLE, $this->monthsAhead, PartitionPolicy::MAX_MONTHS_AHEAD, $missing)
                : self::months('--months-ahead', $monthsAhead, PartitionPolicy::MAX_MONTHS_AHEAD, $missing),
            $retention,
        );
    }

    /**
     * The whole number of months of a setting or an option, from 1 to $max.
     *
     * @throws InvalidArgumentException with $missing when it is not set, and when it is no such number
     */
    private static function months(string $source, ?string $value, ?int $max, string $missing): int
    {
        if (null === $value || '' === $value) {
            throw new InvalidArgumentException($missing);
        }
        if (1 !== preg_match('/^[+-]?\d{1,9}$/D', $value) || (int) $value < 1 || (null !== $max && (int) $value > $max)) {
            throw new InvalidArgumentException(null === $max
                ? sprintf('%s must be a whole number of months, at least 1, not "%s".', $source, $value)
                : sprintf('%s must be a whole number of months from 1 to %d, not "%s".', $source, $max, $value));
        }

        return (int) $value;
    }
}
