<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\DesignSystem;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * The field components of templates/components/DesignSystem/Field, rendered without Symfony Form.
 */
#[CoversNothing]
final class FieldComponentsTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string, array<string, string>}> a component tag and the attributes its control gets
     */
    public static function controls(): iterable
    {
        yield 'text' => ['<twig:DesignSystem:Field:Text id="f" name="n" label="Name" placeholder="Tomato" maxlength="40" autocomplete="off" />', 'input', ['type' => 'text', 'placeholder' => 'Tomato', 'maxlength' => '40', 'autocomplete' => 'off']];
        yield 'textarea' => ['<twig:DesignSystem:Field:Textarea id="f" name="n" label="Notes" rows="3" />', 'textarea', ['rows' => '3']];
        yield 'select' => ['<twig:DesignSystem:Field:Select id="f" name="n" label="Zone" :options="[{value: \'1\', label: \'Zone 1\'}]" autocomplete="off" />', 'select', ['autocomplete' => 'off']];
        yield 'checkbox' => ['<twig:DesignSystem:Field:Checkbox id="f" name="n" label="Perennial" form="other" />', 'input', ['type' => 'checkbox', 'form' => 'other']];
        yield 'date' => ['<twig:DesignSystem:Field:Date id="f" name="n" label="Planted on" min="2026-01-01" max="2026-12-31" />', 'input', ['type' => 'date', 'min' => '2026-01-01', 'max' => '2026-12-31']];
    }

    /**
     * @param array<string, string> $attributes
     */
    #[DataProvider('controls')]
    public function testTheOtherAttributesOfAFieldGoToItsControl(string $tag, string $element, array $attributes): void
    {
        $control = $this->render($tag)->filter($element . '#f');

        self::assertCount(1, $control);
        foreach ($attributes as $name => $value) {
            self::assertSame($value, $control->attr($name), $name);
        }
        self::assertSame('n', $control->attr('name'));
        self::assertNull($control->attr('data-invalid'));
        self::assertNull($control->attr('data-disabled'));
        self::assertNull($control->attr('aria-invalid'));
        self::assertNull($control->attr('aria-describedby'));
    }

    public function testAFieldWithHelpAndErrorsDescribesItsControlWithThem(): void
    {
        $field = $this->render('<twig:DesignSystem:Field:Text id="f" name="n" label="Name" help="The name." :errors="[\'Taken.\', \'Too long.\']" required />');

        self::assertSame('true', $field->filter('[data-slot="field"]')->attr('data-invalid'));
        self::assertSame('Name*', $field->filter('label[for="f"]')->text());
        self::assertSame('The name.', $field->filter('#f_help')->text());
        self::assertSame(['Taken.', 'Too long.'], $field->filter('#f_error[role="alert"] li')->each(static fn(Crawler $error): string => $error->text()));
        $input = $field->filter('input#f');
        self::assertSame('true', $input->attr('aria-invalid'));
        self::assertSame('f_help f_error', $input->attr('aria-describedby'));
        self::assertNotNull($input->attr('required'));
    }

    public function testASelectMarksItsValueAndACheckboxItsState(): void
    {
        $select = $this->render('<twig:DesignSystem:Field:Select id="f" name="n" label="Zone" placeholder="Choose" value="2" :options="[{value: \'1\', label: \'Zone 1\'}, {value: \'2\', label: \'Zone 2\'}]" />');

        self::assertSame([['', 'Choose', false], ['1', 'Zone 1', false], ['2', 'Zone 2', true]], $select->filter('select#f option')->each(static fn(Crawler $option): array => [(string) $option->attr('value'), $option->text(), null !== $option->attr('selected')]));
        self::assertNotNull($this->render('<twig:DesignSystem:Field:Checkbox id="f" name="n" label="Perennial" checked />')->filter('input#f')->attr('checked'));
    }

    private function render(string $tag): Crawler
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return new Crawler($twig->createTemplate($tag)->render());
    }
}
