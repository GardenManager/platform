<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The name and the description of a group.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class GroupType extends AbstractType
{
    public const int MAX_NAME_LENGTH = 255;
    public const int MAX_DESCRIPTION_LENGTH = 1000;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => new TranslatableMessage('group.name.label', domain: 'access'),
                'attr' => ['maxlength' => self::MAX_NAME_LENGTH, 'autocomplete' => 'off'],
            ])
            ->add('description', TextareaType::class, [
                'label' => new TranslatableMessage('group.description.label', domain: 'access'),
                'help' => new TranslatableMessage('group.description.help', domain: 'access'),
                'required' => false,
                'attr' => ['maxlength' => self::MAX_DESCRIPTION_LENGTH],
            ]);
    }

    /**
     * The value of a field in the data of the form, empty for none.
     */
    public static function text(mixed $data, string $field): string
    {
        $value = is_array($data) ? $data[$field] ?? null : null;

        return is_string($value) ? $value : '';
    }
}
