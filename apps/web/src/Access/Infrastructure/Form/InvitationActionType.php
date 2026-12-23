<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * A button that sends an invitation again or revokes it, with the idempotency key that it was rendered with.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class InvitationActionType extends AbstractType
{
    public const string NAME = 'invitation_action';
    public const string KEY = 'idempotencyKey';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add(self::KEY, HiddenType::class, ['label' => false]);
    }
}
