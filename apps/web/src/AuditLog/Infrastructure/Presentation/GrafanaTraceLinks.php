<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Infrastructure\Presentation;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The link to a trace in Explore of the Grafana at GRAFANA_URL, read through the Jaeger data source
 * GRAFANA_TRACES_DATASOURCE in the two hours around the change. Without GRAFANA_URL there is no link.
 */
final readonly class GrafanaTraceLinks
{
    private const int MARGIN_MILLISECONDS = 3_600_000;

    public function __construct(
        #[Autowire(env: 'GRAFANA_URL')]
        private string $grafanaUrl,
        #[Autowire(env: 'GRAFANA_TRACES_DATASOURCE')]
        private string $datasource,
    ) {}

    /**
     * The link to the trace $traceId of a change at $at, or null without a Grafana or for a value that is no trace id.
     */
    public function of(string $traceId, DateTimeImmutable $at): ?string
    {
        if ('' === $this->grafanaUrl || '' === $this->datasource || 1 !== preg_match('/^[0-9a-f]{32}$/D', $traceId)) {
            return null;
        }
        $milliseconds = $at->getTimestamp() * 1000;
        // Grafana's Jaeger data source reads a trace by its id only with an empty queryType.
        $pane = [
            'datasource' => $this->datasource,
            'queries' => [['refId' => 'A', 'datasource' => ['uid' => $this->datasource], 'queryType' => '', 'query' => $traceId]],
            'range' => ['from' => (string) ($milliseconds - self::MARGIN_MILLISECONDS), 'to' => (string) ($milliseconds + self::MARGIN_MILLISECONDS)],
        ];

        return rtrim($this->grafanaUrl, '/') . '/explore?' . http_build_query([
            'schemaVersion' => 1,
            'panes' => json_encode(['trace' => $pane], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'orgId' => 1,
        ]);
    }
}
