<?php

declare(strict_types=1);

namespace GardenManager\E2e;

use Playwright\Page\PageInterface;

/**
 * The automated accessibility check: axe-core with the rules of WCAG 2.0, 2.1 and 2.2 at levels A and AA.
 */
final class Accessibility
{
    private const string AXE = '/usr/local/lib/node_modules/axe-core/axe.min.js';

    private const array TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

    /**
     * Checks the page once its requests and its finite animations have ended, and gives one line per element and
     * broken rule.
     *
     * @return list<string>
     */
    public static function violations(PageInterface $page): array
    {
        $page->waitForLoadState('networkidle');
        self::settle($page);
        if (true !== $page->evaluate('() => typeof window.axe === "object"')) {
            $page->evaluate(self::axe());
        }

        $lines = $page->evaluate(
            <<<'JS'
                async (tags) => {
                    const result = await axe.run(document, {
                        runOnly: { type: 'tag', values: tags },
                        resultTypes: ['violations'],
                    });

                    return result.violations.flatMap((violation) => violation.nodes.map((node) =>
                        `${violation.id} (${violation.impact}) ${node.target.join(' ')}: ${node.failureSummary.replaceAll('\n', ' ')}`
                    ));
                }
                JS,
            self::TAGS,
        );
        if (!is_array($lines)) {
            throw new \UnexpectedValueException('axe-core returned no list of violations');
        }

        return array_values(array_map(static fn(mixed $line): string => is_string($line) ? $line : throw new \UnexpectedValueException('axe-core returned a violation that is no string'), $lines));
    }

    /**
     * The source of axe-core as an expression, since the policy of web blocks a script tag that the test adds.
     */
    private static function axe(): string
    {
        $source = file_get_contents(self::AXE);
        if (false === $source) {
            throw new \RuntimeException(sprintf('%s cannot be read', self::AXE));
        }

        return sprintf('() => { %s }', $source);
    }

    /**
     * Waits until no transition or animation with an end runs, such as a toast moving in or a dialog fading in.
     */
    public static function settle(PageInterface $page): void
    {
        $page->waitForFunction('() => document.getAnimations().every((animation) => animation.playState !== "running" || !Number.isFinite(animation.effect?.getComputedTiming().endTime))');
    }
}
