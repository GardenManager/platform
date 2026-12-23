<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The address to invite, with the idempotency key that the form was rendered with.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class InvitationType extends AbstractType
{
    public const string EMAIL = 'email';
    public const string KEY = 'idempotencyKey';
    public const int MAX_EMAIL_LENGTH = 254;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add(self::EMAIL, EmailType::class, [
                'label' => new TranslatableMessage('invitation.email.label', domain: 'access'),
                'help' => new TranslatableMessage('invitation.email.help', domain: 'access'),
                'attr' => ['maxlength' => self::MAX_EMAIL_LENGTH, 'autocomplete' => 'off', 'spellcheck' => 'false'],
            ])
            ->add(self::KEY, HiddenType::class, ['label' => false]);
    }
}
