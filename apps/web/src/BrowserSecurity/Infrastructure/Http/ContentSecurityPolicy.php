<?php

declare(strict_types=1);

namespace GardenManager\Web\BrowserSecurity\Infrastructure\Http;

use GardenManager\Web\Authentication\Application\Query\ProviderOrigins;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The Content Security Policy of the pages of web: everything from its own origin, inline scripts with the nonce of the
 * page only, and forms also to the provider, since a browser checks the redirects that answer a form too.
 */
final readonly class ContentSecurityPolicy
{
    public const string ENFORCED = 'Content-Security-Policy';
    public const string REPORT_ONLY = 'Content-Security-Policy-Report-Only';

    /** The hash of the style sheet of Turbo's progress bar, the one inline style of a page. */
    public const string PROGRESS_BAR = 'sha256-WAyOw4V+FqDc35lQPyRADLBWbuNK8ahvYEaQIYF1+Ps=';

    public function __construct(
        private ProviderOrigins $provider,
        private UrlGeneratorInterface $urls,
        #[Autowire(env: 'bool:CSP_REPORT_ONLY')]
        private bool $reportOnly,
    ) {}

    /**
     * The name of the header, by whether browsers enforce the policy or only report what it would refuse.
     */
    public function header(): string
    {
        return $this->reportOnly ? self::REPORT_ONLY : self::ENFORCED;
    }

    public function value(?string $nonce): string
    {
        $directives = [
            'default-src' => ["'none'"],
            'script-src' => ["'self'", ...(null === $nonce ? [] : [sprintf("'nonce-%s'", $nonce)])],
            'style-src' => ["'self'", sprintf("'%s'", self::PROGRESS_BAR)],
            'img-src' => ["'self'"],
            'connect-src' => ["'self'"],
            'form-action' => ["'self'", ...$this->provider->all()],
            'frame-ancestors' => ["'none'"],
            'base-uri' => ["'none'"],
            'report-uri' => [$this->urls->generate(ReportController::ROUTE)],
        ];

        return implode('; ', array_map(
            static fn(string $name, array $sources): string => $name . ' ' . implode(' ', $sources),
            array_keys($directives),
            $directives,
        ));
    }
}
