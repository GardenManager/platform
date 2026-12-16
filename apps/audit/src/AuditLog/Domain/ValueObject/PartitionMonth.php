<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * A month in UTC and the name of the partition of audit_entry that holds its entries, audit_entry_<YYYY>_<MM>.
 */
final readonly class PartitionMonth
{
    private const string NAME = '/^audit_entry_(\d{4})_(0[1-9]|1[0-2])$/D';

    private function __construct(
        public DateTimeImmutable $firstDay,
    ) {}

    public static function of(DateTimeInterface $instant): self
    {
        $utc = DateTimeImmutable::createFromInterface($instant)->setTimezone(new DateTimeZone('UTC'));

        return new self($utc->modify('first day of this month midnight'));
    }

    /**
     * The month of a partition name, or null for a name of another form.
     */
    public static function fromPartitionName(string $name): ?self
    {
        if (1 !== preg_match(self::NAME, $name, $matches)) {
            return null;
        }
        $firstDay = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%s-%s-01', $matches[1], $matches[2]), new DateTimeZone('UTC'));

        return false === $firstDay ? null : new self($firstDay);
    }

    public function partitionName(): string
    {
        return 'audit_entry_' . $this->firstDay->format('Y_m');
    }

    /**
     * The first instant after the month.
     */
    public function end(): DateTimeImmutable
    {
        return $this->firstDay->modify('first day of next month');
    }

    public function plus(int $months): self
    {
        return new self($this->firstDay->modify(sprintf('%+d months', $months)));
    }

    public function equals(self $other): bool
    {
        return $this->firstDay->getTimestamp() === $other->firstDay->getTimestamp();
    }

    /**
     * @param iterable<self> $months
     */
    public function isIn(iterable $months): bool
    {
        foreach ($months as $month) {
            if ($this->equals($month)) {
                return true;
            }
        }

        return false;
    }
}
