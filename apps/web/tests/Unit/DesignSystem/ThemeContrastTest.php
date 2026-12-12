<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\DesignSystem;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * The colour pairs the components draw from the tokens of assets/styles/app.css meet WCAG 2.2 AA in the light and the
 * dark theme: 4.5:1 for text (1.4.3) and 3:1 for the boundaries and states of controls (1.4.11). A layer is a token
 * with an optional opacity in percent, as the utility writes it (ring/50), drawn over the layers after it. The colour of
 * a disabled control, the decorative border and the chart colours are not checked.
 */
#[CoversNothing]
final class ThemeContrastTest extends TestCase
{
    private const float TEXT = 4.5;

    private const float CONTROL = 3.0;

    private const string STYLES = __DIR__ . '/../../../assets/styles/app.css';

    private const string TEMPLATES = __DIR__ . '/../../../templates';

    /**
     * @return iterable<string, array{string, list<string>, list<string>, float}>
     */
    public static function pairs(): iterable
    {
        foreach (['light' => ':root', 'dark' => '.dark'] as $theme => $selector) {
            $dark = 'dark' === $theme;
            $texts = [
                'text' => [['foreground'], ['background']],
                'text on a card' => [['card-foreground'], ['card']],
                'text on a popover' => [['popover-foreground'], ['popover']],
                'text on primary' => [['primary-foreground'], ['primary']],
                'text on a hovered primary button' => [['primary-foreground'], ['primary/80', 'background']],
                'text on secondary' => [['secondary-foreground'], ['secondary']],
                'text on accent' => [['accent-foreground'], ['accent']],
                'text on muted' => [['foreground'], ['muted']],
                'muted text' => [['muted-foreground'], ['background']],
                'muted text on a card' => [['muted-foreground'], ['card']],
                'muted text on a popover' => [['muted-foreground'], ['popover']],
                'muted text on muted' => [['muted-foreground'], ['muted']],
                'muted text on accent' => [['muted-foreground'], ['accent']],
                'muted text on a tinted row' => [['muted-foreground'], ['muted/50', 'background']],
                'placeholder of an input' => [['muted-foreground'], $dark ? ['input/30', 'background'] : ['background']],
                'link' => [['primary'], ['background']],
                'destructive text' => [['destructive'], ['background']],
                'destructive text on a card' => [['destructive'], ['card']],
                'destructive text on its tint' => [['destructive'], [$dark ? 'destructive/20' : 'destructive/10', 'background']],
                'destructive text on its hovered tint' => [['destructive'], [$dark ? 'destructive/25' : 'destructive/15', 'background']],
                'destructive text on a focused menu item' => [['destructive'], [$dark ? 'destructive/20' : 'destructive/10', 'popover']],
                'text of the sidebar' => [['sidebar-foreground'], ['sidebar']],
                'label of a sidebar group' => [['sidebar-foreground/70'], ['sidebar']],
                'text on the sidebar primary' => [['sidebar-primary-foreground'], ['sidebar-primary']],
                'text on the sidebar accent' => [['sidebar-accent-foreground'], ['sidebar-accent']],
            ];
            foreach ($texts as $name => [$foreground, $background]) {
                yield sprintf('%s, %s', $name, $theme) => [$selector, $foreground, $background, self::TEXT];
            }

            $controls = [
                'focus ring' => [['ring/50'], ['background']],
                'focus ring on a card' => [['ring/50'], ['card']],
                'focus ring on a popover' => [['ring/50'], ['popover']],
                'focus border' => [['ring'], ['background']],
                'focus ring of the sidebar' => [['sidebar-ring'], ['sidebar']],
                'border of an input' => [['input'], ['background']],
                'border of an input on a card' => [['input'], ['card']],
                'border of an invalid input' => [['destructive'], ['background']],
                'checked checkbox' => [['primary'], ['background']],
            ];
            foreach ($controls as $name => [$foreground, $background]) {
                yield sprintf('%s, %s', $name, $theme) => [$selector, $foreground, $background, self::CONTROL];
            }
        }
    }

    /**
     * @param list<string> $foreground
     * @param list<string> $background
     */
    #[DataProvider('pairs')]
    public function testThePairMeetsTheContrastOfWcagAa(string $selector, array $foreground, array $background, float $minimum): void
    {
        $tokens = self::tokens($selector);
        $surface = self::flatten($tokens, [...$background, 'background']);
        $colour = self::flatten($tokens, [...$foreground, ...$background, 'background']);

        $ratio = self::contrast($colour, $surface);

        self::assertGreaterThanOrEqual($minimum, $ratio, sprintf('%s over %s: %.2f:1', implode(' over ', $foreground), implode(' over ', $background), $ratio));
    }

    /**
     * A ring, border or outline that shows the focus of a component draws a colour whose contrast a pair of this test
     * checks.
     */
    public function testEveryColourOfAFocusIsChecked(): void
    {
        $checked = [];
        foreach (self::pairs() as [, $foreground, , $minimum]) {
            if (self::CONTROL === $minimum) {
                $checked = [...$checked, ...$foreground];
            }
        }
        $templates = new Finder()->files()->in([self::TEMPLATES . '/components', self::TEMPLATES . '/shell'])->name('*.html.twig');

        self::assertTrue($templates->hasResults());
        foreach ($templates as $template) {
            preg_match_all('/focus(?:-visible)?:(?:ring|border|outline)-([a-z][a-z-]*(?:\/\d+)?)(?=[\s"\'])/', $template->getContents(), $colours);
            foreach (array_unique($colours[1]) as $colour) {
                self::assertContains($colour, $checked, sprintf('%s draws the focus in %s', $template->getRelativePathname(), $colour));
            }
        }
    }

    public function testTheConversionMatchesKnownColours(): void
    {
        self::assertEqualsWithDelta([[1.0, 1.0, 1.0], 1.0], self::oklch('oklch(1 0 0)'), 0.0005);
        self::assertEqualsWithDelta([[0.0, 0.0, 0.0], 0.1], self::oklch('oklch(0 0 0 / 10%)'), 0.0005);
        self::assertEqualsWithDelta([[231 / 255, 0.0, 11 / 255], 1.0], self::oklch('oklch(0.577 0.245 27.325)'), 0.01);
        self::assertEqualsWithDelta(21.0, self::contrast([1.0, 1.0, 1.0], [0.0, 0.0, 0.0]), 0.001);
        self::assertEqualsWithDelta(4.54, self::contrast([0x76 / 255, 0x76 / 255, 0x76 / 255], [1.0, 1.0, 1.0]), 0.01);
    }

    public function testEveryColourTokenOfTheThemeIsReadable(): void
    {
        foreach ([':root', '.dark'] as $selector) {
            foreach (self::tokens($selector) as $name => $value) {
                if ('radius' !== $name) {
                    self::assertNotNull(self::oklch($value), sprintf('--%s of %s', $name, $selector));
                }
            }
        }
    }

    /**
     * @return array<string, string> the custom properties of a rule of the theme, by name without dashes; the dark
     *                               theme inherits the light values it does not set
     */
    private static function tokens(string $selector): array
    {
        $styles = new Filesystem()->readFile(self::STYLES);
        $tokens = [];
        foreach (array_unique([':root', $selector]) as $rule) {
            if (1 !== preg_match(sprintf('/^%s\s*\{(.*?)^\}/ms', preg_quote($rule, '/')), $styles, $block)) {
                self::fail(sprintf('No rule for %s', $rule));
            }
            preg_match_all('/--([\w-]+)\s*:\s*([^;]+);/', $block[1] ?? '', $declarations, PREG_SET_ORDER);
            $tokens = [...$tokens, ...array_column($declarations, 2, 1)];
        }

        return $tokens;
    }

    /**
     * Draws the layers from the last to the first, as a browser composites translucent colours in sRGB.
     *
     * @param array<string, string> $tokens
     * @param list<string>          $layers
     *
     * @return array{float, float, float} sRGB from 0 to 1
     */
    private static function flatten(array $tokens, array $layers): array
    {
        $result = [1.0, 1.0, 1.0];
        foreach (array_reverse($layers) as $layer) {
            self::assertSame(1, preg_match('/^([a-z][\w-]*)(?:\/(\d+))?$/', $layer, $parts), $layer);
            $token = $tokens[$parts[1]] ?? self::fail(sprintf('No token --%s', $parts[1]));
            $colour = self::oklch($token) ?? self::fail(sprintf('--%s is no oklch() colour: %s', $parts[1], $token));
            $alpha = $colour[1] * (isset($parts[2]) ? (int) $parts[2] / 100 : 1.0);
            $result = [
                $alpha * $colour[0][0] + (1 - $alpha) * $result[0],
                $alpha * $colour[0][1] + (1 - $alpha) * $result[1],
                $alpha * $colour[0][2] + (1 - $alpha) * $result[2],
            ];
        }

        return $result;
    }

    /**
     * @return array{array{float, float, float}, float}|null the sRGB channels, clipped to the gamut, and the alpha
     */
    private static function oklch(string $value): ?array
    {
        if (1 !== preg_match('/^oklch\(\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*(?:\/\s*([\d.]+)(%?))?\s*\)$/', trim($value), $parts)) {
            return null;
        }
        $lightness = (float) $parts[1];
        $chroma = (float) $parts[2];
        $hue = deg2rad((float) $parts[3]);
        $alpha = isset($parts[4]) && '' !== $parts[4] ? (float) $parts[4] / ('%' === ($parts[5] ?? '') ? 100 : 1) : 1.0;

        $a = $chroma * cos($hue);
        $b = $chroma * sin($hue);
        $l = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;
        $linear = [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
        ];
        $encode = static function (float $channel): float {
            $channel = clamp($channel, 0.0, 1.0);

            return $channel <= 0.0031308 ? 12.92 * $channel : 1.055 * $channel ** (1 / 2.4) - 0.055;
        };

        return [[$encode($linear[0]), $encode($linear[1]), $encode($linear[2])], $alpha];
    }

    /**
     * @param array{float, float, float} $first
     * @param array{float, float, float} $second
     */
    private static function contrast(array $first, array $second): float
    {
        $luminance = static function (array $colour): float {
            $linear = array_map(static fn(float $channel): float => $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4, $colour);

            return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
        };
        $lighter = max($luminance($first), $luminance($second));
        $darker = min($luminance($first), $luminance($second));

        return ($lighter + 0.05) / ($darker + 0.05);
    }
}
