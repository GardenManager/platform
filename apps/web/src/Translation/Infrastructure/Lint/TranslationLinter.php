<?php

declare(strict_types=1);

namespace GardenManager\Web\Translation\Infrastructure\Lint;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Translation\Exception\InvalidResourceException;
use Symfony\Component\Translation\Extractor\ExtractorInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\MessageCatalogue;
use Twig\Environment;

/**
 * Lints the translations of a project with templates/, src/ and translations/: the catalogues, the keys the
 * templates and the PHP code use, found by the extractors of translation:extract, and the text the templates show
 * without a translation.
 */
final readonly class TranslationLinter
{
    private const string CATALOGUE = '/^([a-z][a-z0-9_]*)\+intl-icu\.en\.yaml$/D';

    public function __construct(
        private Environment $twig,
        private ExtractorInterface $extractor,
    ) {}

    /**
     * @return list<Finding> by file and line
     */
    public function lint(string $projectDirectory): array
    {
        $templates = $projectDirectory . '/templates';
        $source = $projectDirectory . '/src';
        $scheme = KeyScheme::forModules($source);
        $findings = [];

        /** @var array<string, array<array-key, string>> $defined */
        $defined = [];
        foreach (self::files($projectDirectory . '/translations', '') as $path) {
            $file = self::relative($path, $projectDirectory);
            $domain = $this->catalogueDomain($file, $scheme, $findings);
            if (null === $domain) {
                continue;
            }
            try {
                $messages = new YamlFileLoader()->load($path, 'en', $domain)->all($domain);
            } catch (InvalidResourceException $exception) {
                $findings[] = new Finding($file, null, 'does not load: ' . $exception->getMessage());

                continue;
            }
            foreach ($messages as $key => $message) {
                $defined[$domain][(string) $key] = $file;
                if (!is_string($message) || '' === trim($message) || in_array($message, [(string) $key, '__' . $key], true)) {
                    $findings[] = new Finding($file, null, sprintf('the key "%s" has no message, or only the placeholder of translation:extract', $key));
                }
            }
        }

        $locations = [];
        $templateChecker = new TemplateChecker($this->twig);
        foreach (self::files($templates, '.twig') as $path) {
            $templateChecker->check($path, self::relative($path, $projectDirectory));
        }
        foreach ($templateChecker->uses() as $use) {
            $locations[$use->domain][$use->key][] = [$use->file, $use->line];
        }
        $phpChecker = new PhpKeyChecker();
        foreach (self::files($source, '.php') as $path) {
            $phpChecker->check($path, self::relative($path, $projectDirectory));
        }
        $findings = [...$findings, ...$templateChecker->findings(), ...$phpChecker->findings()];

        $used = new MessageCatalogue('en');
        foreach ([$templates, $source] as $directory) {
            if (is_dir($directory)) {
                $this->extractor->extract($directory, $used);
            }
        }
        foreach ($used->getDomains() as $domain) {
            if (!is_string($domain)) {
                continue;
            }
            foreach (array_keys($used->all($domain)) as $key) {
                $key = (string) $key;
                $problem = $scheme->domainProblem($domain) ?? $scheme->keyProblem($key);
                if (null === $problem && isset($defined[$domain][$key])) {
                    continue;
                }
                $problem ??= sprintf('is missing from translations/%s+intl-icu.en.yaml', $domain);
                $places = [...$locations[$domain][$key] ?? [], ...self::sources($used, $key, $domain, $projectDirectory)];
                foreach ([] === $places ? [['templates', null]] : array_unique($places, SORT_REGULAR) as [$file, $line]) {
                    $findings[] = new Finding($file, $line, sprintf('the key "%s" %s', $key, $problem));
                }
            }
        }

        foreach ($defined as $domain => $keys) {
            foreach ($keys as $key => $file) {
                $key = (string) $key;
                $problem = $scheme->keyProblem($key) ?? ($used->defines($key, $domain) ? null : 'is not used');
                if (null !== $problem) {
                    $findings[] = new Finding($file, null, sprintf('the key "%s" %s', $key, $problem));
                }
            }
        }

        usort($findings, static fn(Finding $a, Finding $b): int => [$a->file, $a->line ?? 0] <=> [$b->file, $b->line ?? 0]);

        return $findings;
    }

    /**
     * The domain of the catalogue $file, or null with a finding when it is no catalogue of a domain of the app.
     *
     * @param list<Finding> $findings
     */
    private function catalogueDomain(string $file, KeyScheme $scheme, array &$findings): ?string
    {
        if (1 !== preg_match(self::CATALOGUE, substr($file, strlen('translations/')), $matches)) {
            $findings[] = new Finding($file, null, 'is not a catalogue <domain>+intl-icu.en.yaml: the messages are in ICU MessageFormat and English, one file per domain');

            return null;
        }
        if (!in_array($matches[1], $scheme->domains, true)) {
            $findings[] = new Finding($file, null, sprintf('"%s" is none of the domains %s', $matches[1], implode(', ', $scheme->domains)));

            return null;
        }

        return $matches[1];
    }

    /**
     * The places where the PHP extractor found $key.
     *
     * @return list<array{string, ?int}>
     */
    private static function sources(MessageCatalogue $catalogue, string $key, string $domain, string $projectDirectory): array
    {
        $places = [];
        $metadata = $catalogue->getMetadata($key, $domain);
        foreach (is_array($metadata) && is_array($metadata['sources'] ?? null) ? $metadata['sources'] : [] as $source) {
            if (is_string($source) && 1 === preg_match('/^(.*):(\d+)$/', $source, $matches)) {
                $places[] = [self::relative($matches[1], $projectDirectory), (int) $matches[2]];
            }
        }

        return $places;
    }

    /**
     * The files below $directory whose name ends with $suffix, by path.
     *
     * @return list<string>
     */
    private static function files(string $directory, string $suffix): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), $suffix)) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private static function relative(string $path, string $projectDirectory): string
    {
        return str_starts_with($path, $projectDirectory . '/') ? substr($path, strlen($projectDirectory) + 1) : $path;
    }
}
