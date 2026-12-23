<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use GardenManager\Web\Access\Application\View\Member;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The owner whom a member replaces, a choice of the `owners`, and the name of the `member` typed, with the idempotency
 * key that the form was rendered with.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class TransferOwnershipType extends AbstractType
{
    public const string NAME = 'transfer_ownership';
    public const string OWNER = 'fromUserId';
    public const string KEY = 'idempotencyKey';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add(self::OWNER, ChoiceType::class, [
                'label' => new TranslatableMessage('owner.replaced.label', domain: 'access'),
                'choices' => $options['owners'] ?? [],
                'choice_value' => static fn(?Member $owner): string => $owner?->userId->toRfc4122() ?? '',
                'choice_label' => static fn(Member $owner): string => in_array($owner->email, [null, '', $owner->name()], true) ? $owner->name() : sprintf('%s (%s)', $owner->name(), $owner->email),
                'placeholder' => new TranslatableMessage('owner.replaced.placeholder', domain: 'access'),
            ])
            ->add('name', ConfirmedNameType::class, ['member' => $options['member'] ?? null])
            ->add(self::KEY, HiddenType::class, ['label' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['owners', 'member']);
        $resolver->setAllowedTypes('owners', 'array');
        $resolver->setAllowedTypes('member', 'string');
    }
}
