<?php

declare(strict_types=1);

namespace GardenManager\Web\Translation\Infrastructure\Lint;

/**
 * The translation domains of the app, common, ui and one per module, and the shape of a key inside a domain:
 * <object>.<element>[.<variant>], each segment one to three lowercase words joined by underscores.
 */
final readonly class KeyScheme
{
    public const string SHARED_DOMAIN = 'common';

    public const string KIT_DOMAIN = 'ui';

    private const string SEGMENT = '[a-z][a-z0-9]*(?:_[a-z0-9]+){0,2}';

    private const string WORDS = '[a-z][a-z0-9]*(?:_[a-z0-9]+)*';

    /**
     * @param list<string> $domains
     */
    public function __construct(
        public array $domains,
    ) {}

    /**
     * The domains common and ui, and the snake_case name of every module directory in $sourceDirectory.
     */
    public static function forModules(string $sourceDirectory): self
    {
        $domains = [self::SHARED_DOMAIN, self::KIT_DOMAIN];
        $modules = glob($sourceDirectory . '/*', GLOB_ONLYDIR);
        foreach (false === $modules ? [] : $modules as $module) {
            $domains[] = strtolower((string) preg_replace('/(?<=[a-z0-9])[A-Z]/', '_$0', basename($module)));
        }

        return new self($domains);
    }

    /**
     * Why a used key cannot be in $domain, or null when it can.
     */
    public function domainProblem(string $domain): ?string
    {
        if ('messages' === $domain) {
            return "has no domain: a template declares {% trans_default_domain '<domain>' for _self %}, and PHP code and t() pass the domain";
        }
        if (!in_array($domain, $this->domains, true)) {
            return sprintf('has the domain "%s", which is none of %s', $domain, implode(', ', $this->domains));
        }

        return null;
    }

    /**
     * Why $key does not follow the scheme, or null when it does.
     */
    public function keyProblem(string $key): ?string
    {
        if (1 === preg_match('/^' . self::SEGMENT . '(?:\.' . self::SEGMENT . '){1,2}$/D', $key)) {
            return null;
        }
        if (1 === preg_match('/\s/', $key)) {
            return 'is a sentence, not a key of the form <object>.<element>[.<variant>]';
        }
        if (1 === preg_match('/^' . self::WORDS . '(?:\.' . self::WORDS . ')*$/D', $key)) {
            $segments = count(explode('.', $key));

            return $segments < 2 || $segments > 3
                ? sprintf('has %d segments instead of the two or three of <object>.<element>[.<variant>]', $segments)
                : 'reads like a sentence: a segment of it has more than three words';
        }

        return 'is not of the form <object>.<element>[.<variant>] in lowercase snake_case';
    }
}
