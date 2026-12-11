<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\DesignSystem\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * An entry of the collection of zones in ApiViolationMapperTest.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ZoneType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class);
    }
}
