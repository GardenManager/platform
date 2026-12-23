<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Form;

use GardenManager\Web\DesignSystem\Application\View\SavedVersion;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The name of what a form creates or renames, with what the form was rendered with: for a creation the idempotency key,
 * so that sending it twice creates one, and for a change the version it was made on. The labels come from the options.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class NameAndKeyType extends AbstractType
{
    public const int MAX_NAME_LENGTH = 255;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => $options['name_label'] ?? null,
            'help' => $options['name_help'] ?? null,
            'attr' => ['maxlength' => self::MAX_NAME_LENGTH, 'autocomplete' => 'off'],
        ]);
        $builder->add(true === ($options['idempotent'] ?? false) ? 'idempotencyKey' : SavedVersion::FIELD, HiddenType::class, ['label' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('name_label');
        $resolver->setAllowedTypes('name_label', TranslatableMessage::class);
        $resolver->setDefaults(['name_help' => null, 'idempotent' => false]);
        $resolver->setAllowedTypes('name_help', ['null', TranslatableMessage::class]);
        $resolver->setAllowedTypes('idempotent', 'bool');
    }
}
