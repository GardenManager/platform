<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The confirmation of the dialog that makes a member an owner, with the name of the member typed.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class PromoteMemberType extends AbstractType
{
    public const string NAME = 'promote_member';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', ConfirmedNameType::class, ['member' => $options['member'] ?? null]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('member');
        $resolver->setAllowedTypes('member', 'string');
    }
}
