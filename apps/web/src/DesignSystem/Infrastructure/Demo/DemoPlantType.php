<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Demo;

use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The plant form of the component demo, whose fields are named as the properties of the demo API.
 *
 * @extends AbstractType<array<string, mixed>>
 */
#[When(env: 'dev')]
#[When(env: 'test')]
final class DemoPlantType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => new TranslatableMessage('plant.name.label', domain: 'design_system'),
                'help' => new TranslatableMessage('plant.name.help', domain: 'design_system'),
                'attr' => ['maxlength' => 60, 'placeholder' => new TranslatableMessage('plant.name.placeholder', domain: 'design_system')],
            ])
            ->add('notes', TextareaType::class, [
                'label' => new TranslatableMessage('plant.notes.label', domain: 'design_system'),
                'required' => false,
            ])
            ->add('zone', ChoiceType::class, [
                'label' => new TranslatableMessage('plant.zone.label', domain: 'design_system'),
                'choices' => ['1', '2', '3'],
                'choice_label' => static fn(string $zone): TranslatableMessage => new TranslatableMessage('plant.zone.option', ['number' => $zone], 'design_system'),
                'placeholder' => new TranslatableMessage('plant.zone.placeholder', domain: 'design_system'),
            ])
            ->add('plantedOn', DateType::class, [
                'label' => new TranslatableMessage('plant.planted_on.label', domain: 'design_system'),
                'input' => 'string',
                'required' => false,
            ])
            ->add('perennial', CheckboxType::class, [
                'label' => new TranslatableMessage('plant.perennial.label', domain: 'design_system'),
                'help' => new TranslatableMessage('plant.perennial.help', domain: 'design_system'),
                'required' => false,
            ]);
    }
}
