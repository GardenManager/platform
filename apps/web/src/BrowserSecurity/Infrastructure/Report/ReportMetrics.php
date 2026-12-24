<?php

declare(strict_types=1);

namespace GardenManager\Web\BrowserSecurity\Infrastructure\Report;

use OpenTelemetry\API\Globals;

/**
 * The violation reports of browsers by what became of them: logged, or suppressed beyond the limit of a minute or
 * without Valkey.
 */
final readonly class ReportMetrics
{
    public const string REPORTS = 'csp.reports';
    public const string LOGGED = 'logged';
    public const string SUPPRESSED = 'suppressed';

    /**
     * @param self::LOGGED|self::SUPPRESSED $outcome
     */
    public function reported(string $outcome): void
    {
        Globals::meterProvider()->getMeter('garden-manager/web')
            ->createCounter(self::REPORTS, '{report}', 'Violations of the Content Security Policy that browsers reported, by whether the log holds them')
            ->add(1, ['outcome' => $outcome]);
    }
}
