<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Metrics;

use DateTimeImmutable;
use Doctrine\DBAL\Exception;

/**
 * Metrics of a service that its starter records with its own, on the system connection, such as the state of the
 * aggregates that its workflows work on. Every service that implements it is asked.
 */
interface ReportedMetrics
{
    /**
     * @throws Exception when the database does not answer, which the starter handles
     */
    public function record(DateTimeImmutable $now): void;
}
