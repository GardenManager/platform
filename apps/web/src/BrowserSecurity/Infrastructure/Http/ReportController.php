<?php

declare(strict_types=1);

namespace GardenManager\Web\BrowserSecurity\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\BrowserSecurity\Infrastructure\Report\ReportLimit;
use GardenManager\Web\BrowserSecurity\Infrastructure\Report\ReportMetrics;
use GardenManager\Web\BrowserSecurity\Infrastructure\Report\Violation;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Takes the violations of the Content Security Policy that browsers report and logs each as a warning, up to
 * ReportLimit::PER_MINUTE a minute; the metric csp.reports counts them all. Outside the firewall, so a report starts no
 * session.
 */
#[AsController]
#[Route('/csp-reports', name: self::ROUTE, methods: ['POST'])]
#[TenantLess(reason: 'A browser reports without a login.')]
final readonly class ReportController
{
    public const string ROUTE = 'browser_security_report';

    /** The bytes of the longest report it reads. */
    public const int MAX_BYTES = 16384;

    public function __construct(
        private ReportLimit $limit,
        private ReportMetrics $metrics,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(Request $request): Response
    {
        if ((int) $request->headers->get('Content-Length') > self::MAX_BYTES || strlen($body = $request->getContent()) > self::MAX_BYTES) {
            return new Response(status: Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        $violation = Violation::fromReport($body);
        if (null === $violation) {
            return new Response(status: Response::HTTP_BAD_REQUEST);
        }
        $count = $this->limit->count();
        if (null === $count || $count > ReportLimit::PER_MINUTE) {
            $this->metrics->reported(ReportMetrics::SUPPRESSED);
        } else {
            $this->metrics->reported(ReportMetrics::LOGGED);
            $this->logger->warning('A browser reported a violation of the Content Security Policy: {directive} against {blocked} on {page}', [
                'directive' => $violation->directive,
                'blocked' => $violation->blocked,
                'page' => $violation->page,
                'source' => $violation->source,
                'line' => $violation->line,
                'enforced' => $violation->enforced,
            ]);
            if (ReportLimit::PER_MINUTE === $count) {
                $this->logger->warning('The log holds no further violation report of this minute; the metric csp.reports counts them.');
            }
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
