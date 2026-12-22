<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Accepts an invitation: a button and the mark of the invitation that the page shows.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class AcceptInvitationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('invitation', HiddenType::class, ['label' => false]);
    }
}
