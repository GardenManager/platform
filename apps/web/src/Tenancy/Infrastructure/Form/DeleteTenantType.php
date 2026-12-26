<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The name of the tenant, typed to confirm its deletion, which identity compares.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DeleteTenantType extends AbstractType
{
    public const string NAME = 'delete_tenant';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => new TranslatableMessage('delete.name.label', domain: 'tenancy'),
            'help' => new TranslatableMessage('delete.name.help', domain: 'tenancy'),
            'attr' => ['maxlength' => NameAndKeyType::MAX_NAME_LENGTH, 'autocomplete' => 'off'],
        ]);
    }
}
