<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\DesignSystem;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * The theme of assets/styles/app.css, the components in templates/components, the kit's in ui and the shell's in
 * Shell, and the layout of the shell: every colour they use is a token of the theme, so changing the token changes
 * each component that uses it.
 */
#[CoversNothing]
final class ThemeTokensTest extends TestCase
{
    private const string PROJECT = __DIR__ . '/../../..';

    private const string PALETTE = 'red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose|slate|gray|zinc|neutral|stone|black|white';

    private const string COLOUR_UTILITY = 'bg|text|border(?:-[xytrblse])?|ring|ring-offset|outline|fill|stroke|from|via|to|decoration|placeholder|divide|shadow|inset-shadow|inset-ring|caret|accent';

    public function testEveryColourOfTheThemeHasALightAndADarkValue(): void
    {
        $light = $this->declarations(':root');
        $dark = $this->declarations('.dark');

        self::assertNotSame([], $this->themeColours());
        foreach ($this->themeColours() as $colour => $token) {
            self::assertArrayHasKey($token, $light, $colour);
            self::assertArrayHasKey($token, $dark, $colour);
        }
        self::assertSame([], array_diff_key($dark, $light));
    }

    public function testTheRadiusScaleDerivesFromOneToken(): void
    {
        self::assertArrayHasKey('radius', $this->declarations(':root'));
        self::assertSame(7, preg_match_all('/--radius-(?:sm|md|lg|xl|[234]xl):[^;]*var\(--radius\)[^;]*;/', $this->styles()));
    }

    public function testTheTypographyAndTheSpacingAreTokensOfTheTheme(): void
    {
        foreach (['font-sans', 'font-mono', 'font-heading', 'spacing'] as $token) {
            self::assertMatchesRegularExpression(sprintf('/^\s*--%s:\s*[^;]+;/m', $token), $this->styles(), $token);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function components(): iterable
    {
        $templates = new Finder()->files()->in([self::PROJECT . '/templates/components', self::PROJECT . '/templates/shell'])->name('*.html.twig')->sortByName();
        foreach ($templates as $template) {
            yield $template->getRelativePathname() => [$template->getPathname()];
        }
    }

    #[DataProvider('components')]
    public function testAComponentTakesEveryColourFromTheTheme(string $template): void
    {
        foreach ($this->classes(new Filesystem()->readFile($template)) as $class) {
            $utility = $this->utility($class);

            self::assertDoesNotMatchRegularExpression(sprintf('/^(?:%s)-(?:%s)(?:-\d+)?(?:\/\S+)?$/', self::COLOUR_UTILITY, self::PALETTE), $utility, $class);
            self::assertDoesNotMatchRegularExpression('/#[\da-f]{3,8}\b|\b(?:rgba?|hsla?|oklch|oklab|lab|lch|hwb)\(/i', $class, $class);
            if (1 === preg_match(sprintf('/^(?:%s)-([a-z][\w-]*?)(?:\/[\d.]+)?$/', self::COLOUR_UTILITY), $utility, $matches)
                && 1 === preg_match('/(?:^|-)(?:foreground|background|primary|secondary|muted|accent|destructive|card|popover|border|input|ring)$/', $matches[1])) {
                self::assertArrayHasKey($matches[1], $this->themeColours(), $class);
            }
        }
    }

    private function styles(): string
    {
        return new Filesystem()->readFile(self::PROJECT . '/assets/styles/app.css');
    }

    /**
     * @return array<string, string> the custom properties of the rule with this selector, by name without dashes
     */
    private function declarations(string $selector): array
    {
        if (1 !== preg_match(sprintf('/^%s\s*\{(.*?)^\}/ms', preg_quote($selector, '/')), $this->styles(), $rule)) {
            self::fail(sprintf('No rule for %s', $selector));
        }
        preg_match_all('/--([\w-]+)\s*:\s*([^;]+);/', $rule[1] ?? '', $declarations, PREG_SET_ORDER);

        return array_column($declarations, 2, 1);
    }

    /**
     * @return array<string, string> the token of each colour of the theme, such as primary-foreground
     */
    private function themeColours(): array
    {
        preg_match_all('/--color-([\w-]+):\s*var\(--([\w-]+)\);/', $this->styles(), $colours, PREG_SET_ORDER);

        return array_column($colours, 2, 1);
    }

    /**
     * @return list<string> the words of every string literal in a template
     */
    private function classes(string $template): array
    {
        preg_match_all('/([\'"])(.*?)\1/s', $template, $literals, PREG_SET_ORDER);
        $words = [];
        foreach ($literals as $literal) {
            preg_match_all('/\S+/', $literal[2], $found);
            array_push($words, ...$found[0]);
        }

        return $words;
    }

    /**
     * The utility of a class without its variants, its important mark and its negative sign: bg-primary/80 for
     * dark:hover:bg-primary/80.
     */
    private function utility(string $class): string
    {
        $depth = 0;
        $start = 0;
        foreach (str_split($class) as $position => $character) {
            $depth += match ($character) {
                '[', '(' => 1,
                ']', ')' => -1,
                default => 0,
            };
            if (':' === $character && 0 === $depth) {
                $start = $position + 1;
            }
        }

        return ltrim(rtrim(substr($class, $start), '!'), '-!');
    }
}
