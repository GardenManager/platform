<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\DesignSystem\Infrastructure\Form;

use GardenManager\Platform\ApiClient\Problem\ConstraintCode;
use GardenManager\Platform\ApiClient\Problem\Violation;
use GardenManager\Web\DesignSystem\Infrastructure\Form\ApiViolationMapper;
use GardenManager\Web\DesignSystem\Infrastructure\Form\ConstraintMessages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Contracts\Translation\TranslatorInterface;

#[CoversClass(ApiViolationMapper::class)]
#[CoversClass(ConstraintMessages::class)]
final class ApiViolationMapperTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}> the property path of a violation and the path of the form that gets it
     */
    public static function paths(): iterable
    {
        yield 'a field' => ['name', 'name'];
        yield 'a field of a nested form' => ['address.street', 'address.street'];
        yield 'a field of an entry of a collection' => ['zones[1].name', 'zones.1.name'];
        yield 'a compound field that keeps its errors' => ['address', 'address'];
        yield 'an entry of a collection, a compound field whose errors bubble' => ['zones[0]', ''];
        yield 'a field with a property path of its own' => ['watering.minutes', 'duration'];
        yield 'the whole object' => ['', ''];
        yield 'a property without a field' => ['wateringSchedule', ''];
        yield 'a field without the property after it' => ['address.zip', ''];
        yield 'an entry the collection does not have' => ['zones[5].name', ''];
        yield 'a field that is not mapped' => ['confirm', ''];
        yield 'a path that is none' => ['zones[', ''];
    }

    #[DataProvider('paths')]
    public function testAViolationIsAnErrorOfTheFieldItsPathNamesElseOfTheForm(string $propertyPath, string $field): void
    {
        $form = $this->form();

        new ApiViolationMapper($this->translator())->map([new Violation($propertyPath, 'Refused.')], $form);

        $withErrors = [];
        foreach (self::forms($form, '') as $path => $candidate) {
            if (0 < count($candidate->getErrors())) {
                $withErrors[] = $path;
            }
        }
        self::assertSame([$field], $withErrors);
    }

    public function testTheTextOfAKnownConstraintIsAKeyOfCommonAndOfAnyOtherTheMessageOfTheApi(): void
    {
        $form = $this->form();
        $tooLong = new Violation('name', 'This value is too long. It should have 40 characters or less.', ConstraintCode::TooLong->value);
        $taken = new Violation('name', 'A plant with this name already grows in this garden.', 'b5d2a0c4-6f5e-4f6b-9a43-1d6f2c8e7a31');
        $blank = new Violation('address.street', 'This value should not be blank.', ConstraintCode::IsBlank->value);

        new ApiViolationMapper($this->translator())->map([$tooLong, $taken, $blank], $form);

        $errors = array_map(
            static fn(FormError $error): array => [$error->getMessage(), $error->getMessageTemplate(), $error->getCause()],
            iterator_to_array($form->get('name')->getErrors(), false),
        );
        self::assertSame([
            ['common:validation.too_long', 'validation.too_long', $tooLong],
            ['A plant with this name already grows in this garden.', 'A plant with this name already grows in this garden.', $taken],
        ], $errors);
        self::assertSame('common:validation.required', $form->get('address')->get('street')->getErrors()->current()->getMessage());
    }

    /**
     * @return FormInterface<mixed>
     */
    private function form(): FormInterface
    {
        $builder = Forms::createFormFactory()->createBuilder(FormType::class, ['zones' => [['name' => 'North'], ['name' => 'South']]]);
        $builder
            ->add('name', TextType::class)
            ->add($builder->create('address', FormType::class, ['error_bubbling' => false])->add('street', TextType::class))
            ->add('zones', CollectionType::class, ['entry_type' => ZoneType::class])
            ->add('duration', TextType::class, ['property_path' => '[watering][minutes]'])
            ->add('confirm', TextType::class, ['mapped' => false]);

        return $builder->getForm();
    }

    /**
     * @param FormInterface<mixed> $form
     *
     * @return iterable<string, FormInterface<mixed>> the form and its descendants by their path of names
     */
    private static function forms(FormInterface $form, string $path): iterable
    {
        yield $path => $form;
        foreach ($form as $name => $child) {
            yield from self::forms($child, '' === $path ? $name : $path . '.' . $name);
        }
    }

    private function translator(): TranslatorInterface
    {
        return new class implements TranslatorInterface {
            /**
             * @param array<mixed> $parameters
             */
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $domain . ':' . $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };
    }
}
