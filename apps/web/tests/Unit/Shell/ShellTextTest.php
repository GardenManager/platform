<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Shell;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * The templates of the shell and the kit components it is built from show no text of their own: every text node and
 * every attribute a user reads or hears comes from a Twig expression, and no label prop defaults to a literal.
 */
#[CoversNothing]
final class ShellTextTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../../../templates';

    /** Attributes a user reads or a screen reader announces. */
    private const string VISIBLE_ATTRIBUTES = '/^(?:title|alt|placeholder|label|tooltip|aria-(?:label|description|roledescription|placeholder|valuetext)|data-toast-[\w-]*(?:title|description|label)[\w-]*-param)$/i';

    /** A prop that names something to the user, with a default that is a literal and no translation. */
    private const string LITERAL_LABEL_PROP = '/\b(\w*(?:label|Label)|title|description|placeholder|tooltip)\s*=\s*([\'"])([^\'"]*)\2(?!\s*\|\s*trans\b)/';

    /**
     * @return iterable<string, array{string}>
     */
    public static function templates(): iterable
    {
        $templates = new Finder()->files()->in([self::TEMPLATES . '/shell', self::TEMPLATES . '/components/Shell', self::TEMPLATES . '/components/ui'])->name('*.html.twig')->sortByName();
        foreach ($templates as $template) {
            yield substr($template->getPathname(), strlen(self::TEMPLATES) + 1) => [$template->getPathname()];
        }
    }

    #[DataProvider('templates')]
    public function testATemplateHasNoTextOfItsOwn(string $template): void
    {
        self::assertSame([], self::ownText(new Filesystem()->readFile($template)));
    }

    public function testTheCheckFindsTextNodesVisibleAttributesAndLiteralLabelProps(): void
    {
        $source = <<<'TWIG'
            {%- props
                ## string The label.
                label = 'Close',
                closeLabel = 'ui.dialog.close'|trans,
                side = 'left'
            -%}
            {# A comment. #}
            <twig:ui:Button data-action="click->menu#close" aria-label="{{ label }}" title="Menu" class="text-sm">{{ 'shell.user_menu.sign_out'|trans }} Sign out</twig:ui:Button>
            TWIG;

        self::assertSame(['label = \'Close\'', 'title="Menu"', 'Sign out'], self::ownText($source));
    }

    /**
     * @return list<string> the text of a template that does not come from a Twig expression
     */
    private static function ownText(string $source): array
    {
        $found = [];
        preg_match_all('/\{%-?\s*props\b(.*?)-?%\}/s', $source, $props);
        foreach ($props[1] as $declarations) {
            preg_match_all(self::LITERAL_LABEL_PROP, (string) preg_replace('/^\s*##.*$/m', '', $declarations), $literals, PREG_SET_ORDER);
            foreach ($literals as $literal) {
                $found[] = $literal[0];
            }
        }

        $markup = (string) preg_replace(['/\{#.*?#\}/s', '/\{%.*?%\}/s', '/\{\{.*?\}\}/s'], '', $source);
        preg_match_all('/<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $markup, $tags);
        foreach ($tags[0] as $tag) {
            preg_match_all('/\s([:\w.-]+)\s*=\s*("[^"]*"|\'[^\']*\')/', $tag, $attributes, PREG_SET_ORDER);
            foreach ($attributes as $attribute) {
                if (1 === preg_match(self::VISIBLE_ATTRIBUTES, $attribute[1]) && 1 === preg_match('/\p{L}/u', $attribute[2])) {
                    $found[] = $attribute[1] . '=' . $attribute[2];
                }
            }
        }
        $texts = preg_split('/<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $markup);
        foreach (false === $texts ? [] : $texts as $text) {
            if (1 === preg_match('/\p{L}/u', $text)) {
                $found[] = trim((string) preg_replace('/\s+/', ' ', $text));
            }
        }

        return $found;
    }
}
