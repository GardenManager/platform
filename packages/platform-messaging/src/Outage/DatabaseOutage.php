<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outage;

use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The time a worker that keeps trying has been without its database: it tells when to log the loss, a reminder and
 * the return, so that the worker logs each once and not every attempt.
 */
final class DatabaseOutage implements ResetInterface
{
    /**
     * Milliseconds between two reminders of an outage that goes on.
     */
    public const int REMINDER_INTERVAL = 60_000;

    private ?int $since = null;
    private int $remindedAt = 0;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly int $reminderInterval = self::REMINDER_INTERVAL,
    ) {}

    /**
     * Records an attempt that did not reach the database; true when it begins the outage.
     */
    public function failed(): bool
    {
        if (null !== $this->since) {
            return false;
        }
        $this->since = $this->remindedAt = $this->now();

        return true;
    }

    /**
     * The seconds the outage has lasted, once per reminder interval after it began; null otherwise.
     */
    public function reminder(): ?float
    {
        if (null === $this->since) {
            return null;
        }
        $now = $this->now();
        if ($now < $this->remindedAt + $this->reminderInterval) {
            return null;
        }
        $this->remindedAt = $now;

        return self::seconds($now - $this->since);
    }

    /**
     * Ends the outage after an attempt that reached the database: the seconds it lasted, or null when there was none.
     */
    public function ended(): ?float
    {
        if (null === $this->since) {
            return null;
        }
        $seconds = self::seconds($this->now() - $this->since);
        $this->since = null;

        return $seconds;
    }

    public function ongoing(): bool
    {
        return null !== $this->since;
    }

    public function reset(): void
    {
        $this->since = null;
        $this->remindedAt = 0;
    }

    private function now(): int
    {
        return self::milliseconds($this->clock->now());
    }

    private static function milliseconds(DateTimeImmutable $time): int
    {
        return $time->getTimestamp() * 1000 + (int) $time->format('v');
    }

    private static function seconds(int $milliseconds): float
    {
        return round($milliseconds / 1000, 1);
    }
}
