<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Demo;

use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The name of a plant, which the Turbo demo edits inside a Turbo Frame.
 *
 * @extends AbstractType<array<string, mixed>>
 */
#[When(env: 'dev')]
#[When(env: 'test')]
final class DemoPlantNameType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => new TranslatableMessage('plant.name.label', domain: 'design_system'),
            'attr' => ['maxlength' => 60],
        ]);
    }
}
