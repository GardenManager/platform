<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Deletes a group or a role: a button, and whether the dialog told the user what goes along.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ConfirmedDeletionType extends AbstractType
{
    public const string CONFIRMED = 'yes';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('confirmed', HiddenType::class, ['label' => false]);
    }

    public static function confirmed(mixed $data): bool
    {
        return is_array($data) && self::CONFIRMED === ($data['confirmed'] ?? null);
    }
}
