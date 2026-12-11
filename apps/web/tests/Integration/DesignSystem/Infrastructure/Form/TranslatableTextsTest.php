<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\DesignSystem\Infrastructure\Form;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\DesignSystem\Infrastructure\Form\TransformationFailureMessages;
use GardenManager\Web\DesignSystem\Infrastructure\Form\TranslatableTexts;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The texts of a form of web: translatable objects, translated into the view, and the texts of the errors that Symfony
 * Form makes itself, keys of the domain common.
 */
#[CoversClass(TranslatableTexts::class)]
#[CoversClass(TransformationFailureMessages::class)]
final class TranslatableTextsTest extends KernelTestCase
{
    protected function setUp(): void
    {
        CapturedLog::clear();
    }

    public function testTheTextsOfAFieldAreTranslatedIntoItsView(): void
    {
        $view = $this->form([
            'label' => new TranslatableMessage('plant.name.label', domain: 'design_system'),
            'help' => new TranslatableMessage('plant.name.help', domain: 'design_system'),
            'attr' => ['placeholder' => new TranslatableMessage('plant.name.placeholder', domain: 'design_system'), 'maxlength' => 40],
        ])->createView()['field'];

        self::assertSame('Name', self::var($view, 'label'));
        self::assertSame('The name the plant is known by in this garden.', self::var($view, 'help'));
        self::assertSame(['placeholder' => 'Tomato', 'maxlength' => 40], self::var($view, 'attr'));
        self::assertFalse(self::var($view, 'translation_domain'));
        self::assertFalse(self::var($this->form(['label' => false])->createView()['field'], 'label'));
        self::assertNotContains('Translation not found.', CapturedLog::messages());
    }

    public function testTheLabelsOfChoicesAreTranslatedAndDataStaysAsItIs(): void
    {
        $view = $this->form([
            'label' => new TranslatableMessage('plant.zone.label', domain: 'design_system'),
            'choices' => ['1', 'North bed'],
            'choice_label' => static fn(string $zone): TranslatableMessage|string => '1' === $zone ? new TranslatableMessage('plant.zone.option', ['number' => 1], 'design_system') : $zone,
            'placeholder' => new TranslatableMessage('plant.zone.placeholder', domain: 'design_system'),
        ], ChoiceType::class)->createView()['field'];

        $choices = self::var($view, 'choices');
        self::assertIsArray($choices);
        self::assertSame(['Zone 1', 'North bed'], array_map(static fn(mixed $choice): mixed => $choice instanceof ChoiceView ? $choice->label : null, array_values($choices)));
        self::assertSame('Choose a zone', self::var($view, 'placeholder'));
        self::assertSame('', self::var($this->form(['label' => false, 'choices' => ['1'], 'required' => false], ChoiceType::class)->createView()['field'], 'placeholder'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function untranslatable(): iterable
    {
        yield 'no label' => [[], 'label'];
        yield 'a label that is a string' => [['label' => 'Name'], 'label'];
        yield 'a help that is a string' => [['label' => false, 'help' => 'The name of the plant.'], 'help'];
        yield 'a placeholder that is a string' => [['label' => false, 'attr' => ['placeholder' => 'Tomato']], 'attribute placeholder'];
        yield 'a title that is a string' => [['label' => false, 'attr' => ['title' => 'Name']], 'attribute title'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('untranslatable')]
    public function testAFieldWithATextThatIsNoTranslationKeyFailsToRender(array $options, string $text): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(sprintf('The %s of the field "form[field]" is no TranslatableInterface', $text));

        $this->form($options)->createView();
    }

    public function testTheFormAndItsHiddenFieldsNeedNoLabel(): void
    {
        $view = self::factory()->createNamedBuilder('form', FormType::class, null, ['csrf_protection' => false])->add('id', HiddenType::class)->getForm()->createView();

        self::assertNull(self::var($view, 'label'));
        self::assertNull(self::var($view['id'], 'label'));
    }

    public function testTheCsrfErrorAndTheErrorOfAValueTheFormCannotReadAreKeysOfCommon(): void
    {
        $form = $this->form(['label' => new TranslatableMessage('plant.name.label', domain: 'design_system')], IntegerType::class);
        self::assertSame('validation.csrf', $form->getConfig()->getOption('csrf_message'));

        $form->submit(['field' => 'twelve']);

        self::assertSame('Enter a valid number.', $form->get('field')->getErrors()->current()->getMessage());
        self::assertSame('validation.number', $form->get('field')->getErrors()->current()->getMessageTemplate());
        self::assertNotContains('Translation not found.', CapturedLog::messages());
    }

    /**
     * @param array<string, mixed>                     $options
     * @param class-string<FormTypeInterface<mixed>> $type
     *
     * @return FormInterface<mixed>
     */
    private function form(array $options, string $type = TextType::class): FormInterface
    {
        return self::factory()->createNamedBuilder('form', FormType::class, null, ['csrf_protection' => false])->add('field', $type, $options)->getForm();
    }

    private static function var(FormView $view, string $name): mixed
    {
        self::assertArrayHasKey($name, $view->vars);

        return $view->vars[$name];
    }

    private static function factory(): FormFactoryInterface
    {
        $factory = self::getContainer()->get('form.factory');
        self::assertInstanceOf(FormFactoryInterface::class, $factory);

        return $factory;
    }
}
