<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\DesignSystem\Infrastructure\Form;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\DesignSystem\Infrastructure\Form\TranslatableTexts;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Environment;

/**
 * The form theme of templates/form/theme.html.twig, rendered with the texts that TranslatableTexts puts into the view.
 */
#[CoversClass(TranslatableTexts::class)]
final class FormThemeTest extends KernelTestCase
{
    protected function setUp(): void
    {
        CapturedLog::clear();
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages());
    }

    public function testANestedFormIsAFieldSetWithItsLegendHelpAndErrors(): void
    {
        $builder = self::factory()->createNamedBuilder('plant', FormType::class, null, ['csrf_protection' => false]);
        $builder->add($builder->create('address', FormType::class, [
            'label' => new TranslatableMessage('plant.zone.label', domain: 'design_system'),
            'help' => new TranslatableMessage('plant.perennial.help', domain: 'design_system'),
            'error_bubbling' => false,
        ])->add('street', TextType::class, ['label' => new TranslatableMessage('plant.name.label', domain: 'design_system')]));
        $form = $builder->getForm();
        $form->get('address')->addError(new FormError('This address is unknown.'));

        $set = $this->render('{{ form_row(form.address) }}', $form)->filter('fieldset[data-slot="field-set"]');

        self::assertSame('Zone', $set->filter('legend[data-slot="field-legend"]')->text());
        self::assertSame('The plant stays in the bed over winter.', $set->filter('#plant_address_help')->text());
        self::assertSame('This address is unknown.', $set->filter('[data-test="form-errors"] [data-slot="alert-description"]')->text());
        self::assertSame('Name*', $set->filter('[data-slot="field"] label[for="plant_address_street"]')->text());
    }

    public function testTheLabelAndTheHelpOfAFieldRenderOnTheirOwn(): void
    {
        $form = $this->form(TextType::class, [
            'label' => new TranslatableMessage('plant.name.label', domain: 'design_system'),
            'help' => new TranslatableMessage('plant.name.help', domain: 'design_system'),
        ]);

        $page = $this->render('{{ form_label(form.field) }}{{ form_help(form.field) }}', $form);

        self::assertSame('Name*', $page->filter('label[data-slot="field-label"][for="plant_field"]')->text());
        self::assertSame('The name the plant is known by in this garden.', $page->filter('p#plant_field_help[data-slot="field-description"]')->text());
    }

    public function testTheGroupsOfASelectAreOptionGroupsWithTranslatedLabels(): void
    {
        $form = $this->form(ChoiceType::class, [
            'label' => new TranslatableMessage('plant.zone.label', domain: 'design_system'),
            'choices' => ['1', '2', '3'],
            'choice_label' => static fn(string $zone): string => 'Bed ' . $zone,
            'group_by' => static fn(string $zone): TranslatableMessage => '3' === $zone
                ? new TranslatableMessage('patterns.field_set.evening', domain: 'design_system')
                : new TranslatableMessage('patterns.field_set.morning', domain: 'design_system'),
        ]);

        $groups = $this->render('{{ form_widget(form.field) }}', $form)->filter('select#plant_field optgroup[data-slot="native-select-optgroup"]');

        self::assertSame([['Morning', ['Bed 1', 'Bed 2']], ['Evening', ['Bed 3']]], $groups->each(static fn(Crawler $group): array => [
            (string) $group->attr('label'),
            $group->filter('option')->each(static fn(Crawler $option): string => $option->text()),
        ]));
    }

    public function testThePreferredChoicesComeFirstAndAreSelectedWhereTheyAreNotRepeated(): void
    {
        $options = [
            'label' => new TranslatableMessage('plant.zone.label', domain: 'design_system'),
            'choices' => ['1', '2', '3'],
            'choice_label' => static fn(string $zone): string => 'Bed ' . $zone,
            'preferred_choices' => ['3'],
            'data' => '3',
        ];
        $render = fn(array $more): array => $this->render('{{ form_widget(form.field) }}', $this->form(ChoiceType::class, [...$options, ...$more]))
            ->filter('select#plant_field option')
            ->each(static fn(Crawler $option): string => $option->text() . (null !== $option->attr('selected') ? ' (selected)' : '') . (null !== $option->attr('disabled') ? ' (disabled)' : ''));

        self::assertSame(['Bed 3', '------------------- (disabled)', 'Bed 1', 'Bed 2', 'Bed 3 (selected)'], $render([]));
        self::assertSame(['Bed 3 (selected)', '------------------- (disabled)', 'Bed 1', 'Bed 2'], $render(['duplicate_preferred_choices' => false]));
    }

    public function testTheOptionsOfAnExpandedChoiceMayBeDataOrTranslated(): void
    {
        $data = $this->render('{{ form_widget(form.field) }}', $this->form(ChoiceType::class, [
            'label' => new TranslatableMessage('plant.zone.label', domain: 'design_system'),
            'choices' => ['North bed' => 'n', 'South bed' => 's'],
            'expanded' => true,
        ]));
        $texts = $this->render('{{ form_widget(form.field) }}', $this->form(ChoiceType::class, [
            'label' => new TranslatableMessage('plant.zone.label', domain: 'design_system'),
            'choices' => ['1', '2'],
            'choice_label' => static fn(string $zone): TranslatableMessage => new TranslatableMessage('plant.zone.option', ['number' => $zone], 'design_system'),
            'expanded' => true,
            'multiple' => true,
        ]));

        self::assertSame(['North bed', 'South bed'], $data->filter('label')->each(static fn(Crawler $label): string => $label->text()));
        self::assertSame(['Zone 1', 'Zone 2'], $texts->filter('label')->each(static fn(Crawler $label): string => $label->text()));
    }

    public function testANewLoginRestoresWhatTheFormWasRenderedWithButNotItsToken(): void
    {
        $builder = self::factory()->createNamedBuilder('plant', FormType::class, ['version' => '"3"', 'idempotencyKey' => 'k', 'confirmed' => 'yes'], ['csrf_token_id' => 'submit']);
        foreach (['version', 'idempotencyKey', 'confirmed'] as $field) {
            $builder->add($field, HiddenType::class, ['label' => false]);
        }
        $form = $builder->getForm();

        $page = $this->render('{{ form(form) }}', $form);

        self::assertSame(
            ['plant[version]' => 'true', 'plant[idempotencyKey]' => 'true', 'plant[confirmed]' => null, 'plant[_token]' => null],
            array_column($page->filter('input[type="hidden"]')->each(static fn(Crawler $field): array => [$field->attr('name'), $field->attr('data-keep')]), 1, 0),
        );
        self::assertNull($page->filter('form')->attr('data-keep-submitted'));
    }

    public function testAFormThatShowsSubmittedValuesAgainSaysSoUnlessItIsAFilter(): void
    {
        foreach (['POST' => 'data-keep-submitted', 'GET' => null] as $method => $marker) {
            $form = self::factory()->createNamedBuilder('plant', FormType::class, null, ['csrf_protection' => false, 'method' => $method])->getForm();
            $form->submit([]);

            self::assertSame($marker, $this->render('{{ form(form) }}', $form)->filter('form')->attr('data-keep-submitted'));
        }
    }

    /**
     * @param class-string<\Symfony\Component\Form\FormTypeInterface<mixed>> $type
     * @param array<string, mixed>                                            $options
     *
     * @return FormInterface<mixed>
     */
    private function form(string $type, array $options): FormInterface
    {
        return self::factory()->createNamedBuilder('plant', FormType::class, null, ['csrf_protection' => false])->add('field', $type, $options)->getForm();
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function render(string $template, FormInterface $form): Crawler
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return new Crawler($twig->createTemplate($template)->render(['form' => $form->createView()]));
    }

    private static function factory(): FormFactoryInterface
    {
        $factory = self::getContainer()->get('form.factory');
        self::assertInstanceOf(FormFactoryInterface::class, $factory);

        return $factory;
    }
}
