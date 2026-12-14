<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The name of what a form creates or renames and, for a creation, the idempotency key the form was rendered with, so
 * that sending it twice creates one. The labels come from the options.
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
        if (true === ($options['idempotent'] ?? false)) {
            $builder->add('idempotencyKey', HiddenType::class, ['label' => false]);
        }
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
