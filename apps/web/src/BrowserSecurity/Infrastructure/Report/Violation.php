<?php

declare(strict_types=1);

namespace GardenManager\Web\BrowserSecurity\Infrastructure\Report;

use JsonException;

/**
 * What a browser reports about a violation of the Content Security Policy, without the queries and fragments of its
 * URLs. Anybody can send one, so every value is checked or cut.
 */
final readonly class Violation
{
    private const int MAX_URL = 300;
    private const string KEYWORD = '/^[a-z][a-z-]{0,39}$/D';

    private function __construct(
        public string $directive,
        public string $blocked,
        public string $page,
        public ?string $source,
        public ?int $line,
        public bool $enforced,
    ) {}

    /**
     * The violation in the body of an `application/csp-report`, or null when it holds none.
     */
    public static function fromReport(string $json): ?self
    {
        try {
            $body = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        $report = is_array($body) ? $body['csp-report'] ?? null : null;
        if (!is_array($report)) {
            return null;
        }
        $directive = $report['effective-directive'] ?? $report['violated-directive'] ?? null;
        $directive = is_string($directive) ? explode(' ', $directive)[0] : '';
        $blocked = self::source($report['blocked-uri'] ?? null);
        $page = self::source($report['document-uri'] ?? null);
        if (1 !== preg_match(self::KEYWORD, $directive) || null === $blocked || null === $page) {
            return null;
        }
        $line = $report['line-number'] ?? null;

        return new self($directive, $blocked, $page, self::source($report['source-file'] ?? null), is_int($line) ? $line : null, 'report' !== ($report['disposition'] ?? null));
    }

    /**
     * A URL without its user, query and fragment, or a keyword such as `inline`, `eval` or `data`.
     */
    private static function source(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        if (1 === preg_match(self::KEYWORD, $value)) {
            return $value;
        }
        $url = parse_url($value);
        if (!is_array($url) || !isset($url['scheme'], $url['host'])) {
            return null;
        }
        $port = isset($url['port']) ? ':' . $url['port'] : '';

        return mb_strcut($url['scheme'] . '://' . $url['host'] . $port . ($url['path'] ?? ''), 0, self::MAX_URL);
    }
}
