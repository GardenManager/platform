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
 * every attribute a user reads or hears comes from a translation or a variable. A literal fails in the markup, printed
 * by an expression, as the value of a visible attribute in a hash or of a dynamic prop, and as the default of a label
 * prop or the value of a label variable without a translation.
 */
#[CoversNothing]
final class ShellTextTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../../../templates';

    /** Attributes a user reads or a screen reader announces, also as the dynamic prop of a component (`:label`). */
    private const string VISIBLE_ATTRIBUTES = '/^:?(?:title|alt|placeholder|label|tooltip|aria-(?:label|description|roledescription|placeholder|valuetext)|data-toast-[\w-]*(?:title|description|label)[\w-]*-param)$/i';

    /** The expression of a dynamic prop that is a literal with a letter and no translation. */
    private const string LITERAL_EXPRESSION = '/^\s*([\'"])([^\'"]*\p{L}[^\'"]*)\1\s*$/u';

    /** A prop or variable that names something to the user, set to a literal without a translation. */
    private const string LITERAL_LABEL_PROP = '/\b(\w*(?:label|Label)|title|description|placeholder|tooltip)\s*=\s*([\'"])([^\'"]*)\2(?!\s*\|\s*trans\b)/';

    /** A visible attribute in a hash of an expression, set to a literal with a letter and no translation. */
    private const string LITERAL_VISIBLE_KEY = '/([\'"]?)(title|alt|placeholder|label|tooltip|aria-(?:label|description|roledescription|placeholder|valuetext))\1\s*:\s*([\'"])([^\'"]*\p{L}[^\'"]*)\3(?!\s*\|\s*trans\b)/u';

    /** An expression that prints a literal with a letter without a translation. */
    private const string PRINTED_LITERAL = '/\{\{-?\s*([\'"])([^\'"]*\p{L}[^\'"]*)\1\s*-?\}\}/u';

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
            {%- set title = 'Settings' -%}
            {%- set _id = 'menu-' ~ id -%}
            {%- set trigger_attrs = {'aria-haspopup': 'menu', 'aria-label': 'Open menu', title: 'ui.menu.open'|trans} -%}
            {# A comment. #}
            <nav {{ attributes.defaults({'aria-label': 'breadcrumb', title: 'ui.breadcrumb.label'|trans, class: 'flex gap-2'}) }}>{{ 'More' }}</nav>
            <twig:ui:Button data-action="click->menu#close" aria-label="{{ label }}" title="Menu" class="text-sm">{{ 'shell.user_menu.sign_out'|trans }} Sign out</twig:ui:Button>
            <twig:ui:Sidebar:Trigger :label="'Toggle'" :tooltip="entry.label" :title="'ui.sidebar.toggle'|trans" />
            TWIG;

        self::assertSame([
            'label = \'Close\'',
            'title = \'Settings\'',
            '\'aria-label\': \'Open menu\'',
            '\'aria-label\': \'breadcrumb\'',
            '{{ \'More\' }}',
            'title="Menu"',
            ':label="\'Toggle\'"',
            'Sign out',
        ], self::ownText($source));
    }

    /**
     * @return list<string> the text of a template that does not come from a Twig expression
     */
    private static function ownText(string $source): array
    {
        $found = [];
        preg_match_all('/\{%-?\s*(?:props|set)\b(.*?)-?%\}/s', $source, $tags);
        foreach ($tags[1] as $declarations) {
            $declarations = (string) preg_replace('/^\s*##.*$/m', '', $declarations);
            preg_match_all(self::LITERAL_LABEL_PROP, $declarations, $literals, PREG_SET_ORDER);
            foreach ($literals as $literal) {
                $found[] = $literal[0];
            }
            preg_match_all(self::LITERAL_VISIBLE_KEY, $declarations, $literals, PREG_SET_ORDER);
            foreach ($literals as $literal) {
                $found[] = $literal[0];
            }
        }
        preg_match_all('/\{\{.*?\}\}/s', $source, $expressions);
        foreach ($expressions[0] as $expression) {
            preg_match_all(self::LITERAL_VISIBLE_KEY, $expression, $literals, PREG_SET_ORDER);
            foreach ($literals as $literal) {
                $found[] = $literal[0];
            }
            if (1 === preg_match(self::PRINTED_LITERAL, $expression)) {
                $found[] = $expression;
            }
        }

        $markup = (string) preg_replace(['/\{#.*?#\}/s', '/\{%.*?%\}/s', '/\{\{.*?\}\}/s'], '', $source);
        preg_match_all('/<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $markup, $tags);
        foreach ($tags[0] as $tag) {
            preg_match_all('/\s([:\w.-]+)\s*=\s*("[^"]*"|\'[^\']*\')/', $tag, $attributes, PREG_SET_ORDER);
            foreach ($attributes as $attribute) {
                if (1 !== preg_match(self::VISIBLE_ATTRIBUTES, $attribute[1])) {
                    continue;
                }
                $literal = str_starts_with($attribute[1], ':')
                    ? 1 === preg_match(self::LITERAL_EXPRESSION, substr($attribute[2], 1, -1))
                    : 1 === preg_match('/\p{L}/u', $attribute[2]);
                if ($literal) {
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
