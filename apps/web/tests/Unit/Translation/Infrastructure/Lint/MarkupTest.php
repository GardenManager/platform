<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Translation\Infrastructure\Lint;

use GardenManager\Web\Translation\Infrastructure\Lint\Markup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Markup::class)]
final class MarkupTest extends TestCase
{
    public function testTextNodesWithALetterAreFoundAtTheLineOfTheirText(): void
    {
        $markup = new Markup();
        $markup->text("<div class=\"flex\">\n    <p>\n        Watering starts at dawn.\n    </p>\n    <span>&times; &nbsp; 42 · —</span>\n</div>\n", 3);

        self::assertSame([[5, 'hard-coded text "Watering starts at dawn."']], $markup->found());
    }

    public function testVisibleAttributesAreFoundAndOthersAreNot(): void
    {
        $markup = new Markup();
        $markup->text('<input type="search" class="w-full" title="Search" placeholder=\'Name\' ARIA-LABEL=Plants data-action="click->menu#close" data-toast-title-param="Saved" data-toast-type-param="success" disabled>', 1);

        self::assertSame([
            [1, 'hard-coded text in the attribute title: "Search"'],
            [1, 'hard-coded text in the attribute placeholder: "Name"'],
            [1, 'hard-coded text in the attribute ARIA-LABEL: "Plants"'],
            [1, 'hard-coded text in the attribute data-toast-title-param: "Saved"'],
        ], $markup->found());
    }

    public function testTheConfirmationOfTurboAndStimulusValuesNamedLikeATextAreFound(): void
    {
        $markup = new Markup();
        $markup->text("<a href=\"/beds/3\" data-turbo-method=\"delete\" data-turbo-confirm=\"Delete this bed?\">\n<div data-controller=\"clipboard\" data-clipboard-success-message-value=\"Copied\" data-clipboard-timeout-value=\"slow\"></div>\n<div data-tooltip-placement-value=\"top\" data-message-scroller-auto-scroll-value=\"true\" data-toast-action-label-param=\"Undo\"></div>", 1);

        self::assertSame([
            [1, 'hard-coded text in the attribute data-turbo-confirm: "Delete this bed?"'],
            [2, 'hard-coded text in the attribute data-clipboard-success-message-value: "Copied"'],
            [3, 'hard-coded text in the attribute data-toast-action-label-param: "Undo"'],
        ], $markup->found());
    }

    public function testTheValueOfAnInputIsFoundUnlessTheTypeHidesIt(): void
    {
        $markup = new Markup();
        $markup->text("<input type=\"submit\" value=\"Save changes\">\n<input value=\"Raised bed\" name=\"bed\">\n<input value=\"csrf\" type=\"hidden\">\n<input type=\"checkbox\" value=\"tomatoes\">\n<input type=\"", 1);
        $markup->hole();
        $markup->text("\" value=\"Basil\">\n<button value=\"save\">", 5);

        self::assertSame([
            [1, 'hard-coded text in the attribute value: "Save changes"'],
            [2, 'hard-coded text in the attribute value: "Raised bed"'],
            [5, 'hard-coded text in the attribute value: "Basil"'],
        ], $markup->found());
    }

    public function testCommentsScriptsStylesAndDeclarationsHoldNoText(): void
    {
        $markup = new Markup();
        $markup->text("<!DOCTYPE html>\n<!-- A note for developers -->\n<script>if (a < b) { start('Watering'); }</script>\n<style>p::after { content: 'More'; }</style>\n", 1);

        self::assertSame([], $markup->found());
    }

    public function testALessThanSignInTextIsText(): void
    {
        $markup = new Markup();
        $markup->text('<p>3 < 5 is true</p>', 1);

        self::assertSame([[1, 'hard-coded text "3 < 5 is true"']], $markup->found());
    }

    public function testACharacterReferenceOfALetterIsText(): void
    {
        $markup = new Markup();
        $markup->text('<p>&Eacute;</p><p>&#169; 2026</p>', 1);

        self::assertSame([[1, 'hard-coded text "&Eacute;"']], $markup->found());
    }

    public function testAHoleTellsWhetherAUserReadsWhatItWrites(): void
    {
        $markup = new Markup();

        $markup->text('<p>', 1);
        self::assertTrue($markup->hole(), 'in a text node');
        $markup->text('</p><div ', 1);
        self::assertFalse($markup->hole(), 'between the attributes of a tag');
        $markup->text(' class="', 1);
        self::assertFalse($markup->hole(), 'in the value of an attribute nobody reads');
        $markup->text('" aria-label="', 1);
        self::assertTrue($markup->hole(), 'in the value of a visible attribute');
        $markup->text('" title=', 1);
        self::assertTrue($markup->hole(), 'as the unquoted value of a visible attribute');
        $markup->text('></div><script>', 1);
        self::assertFalse($markup->hole(), 'in a script');
        $markup->text('</script><', 1);
        self::assertFalse($markup->hole(), 'as the name of a tag');
        $markup->text(' title="Menu">', 1);

        self::assertSame([[1, 'hard-coded text in the attribute title: "Menu"']], $markup->found());
    }

    public function testTheLiteralPartOfAVisibleAttributeAroundAHoleIsFound(): void
    {
        $markup = new Markup();
        $markup->text("<p\n    title=\"Hello ", 7);
        $markup->hole();
        $markup->text('!" class="', 8);
        $markup->hole();
        $markup->text(' p-2">', 8);

        self::assertSame([[8, 'hard-coded text in the attribute title: "Hello !"']], $markup->found());
    }

    public function testAHoleEndsARunOfText(): void
    {
        $markup = new Markup();
        $markup->text('<p>Signed in as ', 2);
        $markup->hole();
        $markup->text('</p>', 2);

        self::assertSame([[2, 'hard-coded text "Signed in as"']], $markup->found());
    }

    public function testALongTextIsShortened(): void
    {
        $markup = new Markup();
        $markup->text('<p>' . str_repeat('watering ', 10) . '</p>', 1);

        self::assertSame([[1, 'hard-coded text "watering watering watering watering watering watering water…"']], $markup->found());
    }
}
